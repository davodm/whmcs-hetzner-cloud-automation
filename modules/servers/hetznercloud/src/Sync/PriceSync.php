<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Sync;

use LastWall\HetznerCloud\Catalog\Catalog;
use WHMCS\Database\Capsule;

/**
 * Keeps WHMCS sale prices in step with Hetzner's net price list.
 *
 * Hetzner's /pricing is the source of truth. We remember the last prices we
 * saw (mod_hetznercloud_price_snapshot) and when one moves, every WHMCS price
 * built on it is scaled by the same ratio, so each administrator's markup
 * survives. Nothing is written without apply=true, and a change bigger than
 * $maxPct is held for a human instead of being applied.
 *
 * ponytail: the Server Type picker's per-plan option prices are not synced
 * (they use the cheapest location); add when pickers are used in production.
 */
final class PriceSync
{
    public const TABLE = 'mod_hetznercloud_price_snapshot';

    public function __construct(private readonly Catalog $catalog)
    {
    }

    public static function install(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable(self::TABLE)) {
            $schema->create(self::TABLE, function ($table) {
                $table->string('price_key', 96)->primary();
                $table->decimal('net_monthly', 12, 4);
                $table->integer('updated_at')->default(0);
            });
        }
    }

    /**
     * @return array{ok:bool,baseline:bool,changes:list<array{key:string,old:float,new:float,pct:float,applied:bool,held:bool}>}
     */
    public function run(bool $apply, float $maxPct = 25.0): array
    {
        self::install();

        $current = $this->current();

        if (!$current) {
            return ['ok' => false, 'baseline' => false, 'changes' => []];
        }

        $stored = $this->stored();

        if (!$stored) {
            if ($apply) {
                $this->remember($current);
            }

            return ['ok' => true, 'baseline' => true, 'changes' => []];
        }

        $changes = [];
        $newKeys = [];

        foreach ($current as $key => $net) {
            if (!isset($stored[$key])) {
                $newKeys[$key] = $net;
            } elseif (abs($net - $stored[$key]) >= 0.005) {
                $pct = $stored[$key] > 0 ? ($net - $stored[$key]) / $stored[$key] * 100 : 100.0;
                $changes[] = ['key' => $key, 'old' => $stored[$key], 'new' => $net, 'pct' => round($pct, 1),
                    'applied' => false, 'held' => abs($pct) > $maxPct];
            }
        }

        if ($apply) {
            $this->remember($newKeys);

            foreach ($changes as &$change) {
                if ($change['held']) {
                    continue;
                }

                $this->reprice($change['key'], $change['new'] / $change['old']);
                $this->remember([$change['key'] => $change['new']]);
                $change['applied'] = true;
            }
            unset($change);
        }

        return ['ok' => true, 'baseline' => false, 'changes' => $changes];
    }

    /**
     * Net monthly EUR per price key, from a fresh /pricing and server type list.
     *
     * @return array<string,float>
     */
    public function current(): array
    {
        $prices = [];

        foreach ($this->catalog->serverTypes() as $type) {
            foreach ($type['prices'] as $location => $net) {
                $prices["type:{$type['name']}:{$location}"] = (float) $net;
            }
        }

        foreach ((array) ($this->catalog->pricing()['floating_ips'] ?? []) as $entry) {
            if (($entry['type'] ?? '') !== 'ipv4') {
                continue;
            }
            foreach ((array) ($entry['prices'] ?? []) as $price) {
                $net = (float) ($price['price_monthly']['net'] ?? 0);
                if ($net > 0 && !empty($price['location'])) {
                    $prices["floating_ip:{$price['location']}"] = $net;
                }
            }
        }

        return $prices;
    }

    /** @return array<string,float> */
    private function stored(): array
    {
        $rows = [];
        foreach (Capsule::table(self::TABLE)->get() as $row) {
            $rows[(string) $row->price_key] = (float) $row->net_monthly;
        }

        return $rows;
    }

    /** @param array<string,float> $prices */
    private function remember(array $prices): void
    {
        foreach ($prices as $key => $net) {
            Capsule::table(self::TABLE)->updateOrInsert(['price_key' => $key], ['net_monthly' => $net, 'updated_at' => time()]);
        }
    }

    /** Scale every WHMCS price that is built on $key. */
    private function reprice(string $key, float $ratio): void
    {
        [$kind, $first, $location] = array_pad(explode(':', $key), 3, '');
        $location = $kind === 'type' ? $location : $first;

        foreach (Capsule::table('tblproducts')->where('servertype', 'hetznercloud')->get(['id', 'configoption2', 'configoption3']) as $product) {
            $productType = trim(explode('|', (string) $product->configoption2)[0]);
            $productLocation = trim(explode('|', (string) $product->configoption3)[0]);

            if ($productLocation !== $location || ($kind === 'type' && $productType !== $first)) {
                continue;
            }

            if ($kind === 'type') {
                $this->scale('product', (int) $product->id, $ratio);
            }

            // Backups cost 20% of the server price, so they follow the plan; IPs follow their own price.
            $this->scaleOption((int) $product->id, $kind === 'type' ? 'Enable Backup' : 'Floating IPs', $ratio);
        }
    }

    private function scaleOption(int $productId, string $optionName, float $ratio): void
    {
        $groups = Capsule::table('tblproductconfiglinks')->where('pid', $productId)->pluck('gid');
        $options = Capsule::table('tblproductconfigoptions')->whereIn('gid', $groups)->where('optionname', $optionName)->pluck('id');

        foreach (Capsule::table('tblproductconfigoptionssub')->whereIn('configid', $options)->pluck('id') as $subId) {
            $this->scale('configoptions', (int) $subId, $ratio);
        }
    }

    private function scale(string $type, int $relId, float $ratio): void
    {
        $rows = Capsule::table('tblpricing')->where('type', $type)->where('relid', $relId)->get(['id', 'monthly']);

        foreach ($rows as $row) {
            if ((float) $row->monthly > 0) {
                Capsule::table('tblpricing')->where('id', $row->id)->update(['monthly' => round((float) $row->monthly * $ratio, 2)]);
            }
        }
    }
}
