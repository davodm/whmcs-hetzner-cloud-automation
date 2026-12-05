<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Sync;

use LastWall\HetznerCloud\Catalog\Catalog;
use LastWall\HetznerCloud\Whmcs\Settings;
use WHMCS\Database\Capsule;

/**
 * Notices when Hetzner retires server types, locations or images, and stops
 * offering them to new orders. Existing services are never modified: options
 * are hidden (not deleted), so a stored order value still resolves.
 */
final class CatalogSync
{
    private const OPTIONS = ['Server Type' => 'types', 'Location' => 'locations', 'OS Image' => 'images'];

    public function __construct(private readonly Catalog $catalog)
    {
    }

    /**
     * @return array{ok:bool,added:array<string,list<string>>,removed:array<string,list<string>>,hidden:int}
     */
    public function run(bool $apply): array
    {
        $fresh = $this->fresh();

        // An API failure yields empty lists; treating that as "everything was
        // retired" would hide every product from new orders.
        if (!$fresh['types'] || !$fresh['locations'] || !$fresh['images']) {
            return ['ok' => false, 'added' => [], 'removed' => [], 'hidden' => 0];
        }

        $saved = json_decode((string) Settings::get('catalog_snapshot', ''), true);
        $added = [];
        $removed = [];

        foreach ($fresh as $kind => $names) {
            $before = is_array($saved[$kind] ?? null) ? $saved[$kind] : $names;
            $added[$kind] = array_values(array_diff($names, $before));
            $removed[$kind] = array_values(array_diff($before, $names));
        }

        $hidden = 0;

        if ($apply) {
            $hidden = $this->hideRetired($fresh);
            Settings::set('catalog_snapshot', json_encode($fresh));
        }

        return ['ok' => true, 'added' => array_filter($added), 'removed' => array_filter($removed), 'hidden' => $hidden];
    }

    /** @return array{types:list<string>,locations:list<string>,images:list<string>} */
    private function fresh(): array
    {
        $names = static fn (array $items): array => array_values(array_map(static fn (array $i): string => (string) $i['name'], $items));

        return [
            'types' => $names($this->catalog->serverTypes()),
            'locations' => $names($this->catalog->locations()),
            'images' => $names(array_filter($this->catalog->images(), static fn (array $i): bool => $i['type'] === 'system')),
        ];
    }

    /**
     * Hide option entries and fixed-plan products that are no longer sold.
     *
     * @param array{types:list<string>,locations:list<string>,images:list<string>} $fresh
     */
    private function hideRetired(array $fresh): int
    {
        $hidden = 0;

        foreach (self::OPTIONS as $optionName => $kind) {
            $ids = Capsule::table('tblproductconfigoptions')->where('optionname', $optionName)->pluck('id');

            foreach (Capsule::table('tblproductconfigoptionssub')->whereIn('configid', $ids)->where('hidden', '')->get(['id', 'optionname']) as $sub) {
                if (!in_array(trim(explode('|', (string) $sub->optionname)[0]), $fresh[$kind], true)) {
                    Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['hidden' => 'on']);
                    $hidden++;
                }
            }
        }

        foreach (Capsule::table('tblproducts')->where('servertype', 'hetznercloud')->where('hidden', 0)->get(['id', 'configoption2']) as $product) {
            $type = trim(explode('|', (string) $product->configoption2)[0]);

            if ($type !== '' && !in_array($type, $fresh['types'], true)) {
                Capsule::table('tblproducts')->where('id', $product->id)->update(['hidden' => 1]);
                $hidden++;
            }
        }

        return $hidden;
    }
}
