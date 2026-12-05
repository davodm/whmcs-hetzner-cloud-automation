<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Resources;

use LastWall\HetznerCloud\Support\Env;
use WHMCS\Database\Capsule;

/**
 * Label ownership plus the mod_hetznercloud_resources cache.
 *
 * Hetzner labels are the source of truth for which resource belongs to which
 * WHMCS service; the table only saves an API round trip for listings and limits.
 */
final class Tracker
{
    /**
     * Labels stamped onto every Hetzner resource the module creates.
     *
     * @param array<string,mixed> $params WHMCS module params
     * @return array<string,string>
     */
    public static function labels(array $params): array
    {
        $labels = [
            'whmcs' => 'true',
            'whmcs_service' => (string) ($params['serviceid'] ?? '0'),
        ];

        if (!empty($params['clientsdetails']['userid'])) {
            $labels['whmcs_client'] = (string) $params['clientsdetails']['userid'];
        }
        if (!empty($params['pid'])) {
            $labels['whmcs_product'] = (string) $params['pid'];
        }

        return $labels;
    }

    public static function selector(int $serviceId): string
    {
        return 'whmcs_service==' . $serviceId;
    }

    /** @param array<string,mixed> $meta */
    public static function track(int $serviceId, string $type, int|string $resourceId, string $name = '', array $meta = []): bool
    {
        if (!$serviceId || !$resourceId) {
            return false;
        }

        try {
            Capsule::table('mod_hetznercloud_resources')->updateOrInsert(
                ['type' => $type, 'resource_id' => (string) $resourceId],
                [
                    'serviceid' => $serviceId,
                    'name' => mb_substr($name, 0, 190),
                    'meta' => json_encode($meta),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]
            );

            return true;
        } catch (\Exception $e) {
            Env::log('TrackResource', "{$type}/{$resourceId}", $e->getMessage());

            return false;
        }
    }

    public static function untrack(string $type, int|string $resourceId): bool
    {
        try {
            Capsule::table('mod_hetznercloud_resources')
                ->where('type', $type)
                ->where('resource_id', (string) $resourceId)
                ->delete();

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    public static function untrackService(int $serviceId): bool
    {
        try {
            Capsule::table('mod_hetznercloud_resources')->where('serviceid', $serviceId)->delete();

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @return list<array{id:mixed,type:string,resource_id:string,name:string,meta:array<mixed>}>
     */
    public static function tracked(int $serviceId, ?string $type = null): array
    {
        try {
            $query = Capsule::table('mod_hetznercloud_resources')->where('serviceid', $serviceId);

            if ($type !== null) {
                $query->where('type', $type);
            }

            $rows = [];
            foreach ($query->orderBy('id')->get() as $row) {
                $rows[] = [
                    'id' => $row->id,
                    'type' => $row->type,
                    'resource_id' => $row->resource_id,
                    'name' => $row->name,
                    'meta' => json_decode((string) $row->meta, true) ?: [],
                ];
            }

            return $rows;
        } catch (\Exception) {
            return [];
        }
    }

    /** Service that owns a resource, 0 when unknown. Authorises client actions. */
    public static function owner(string $type, int|string $resourceId): int
    {
        try {
            return (int) Capsule::table('mod_hetznercloud_resources')
                ->where('type', $type)
                ->where('resource_id', (string) $resourceId)
                ->value('serviceid');
        } catch (\Exception) {
            return 0;
        }
    }

    /**
     * Replace the cached set for one type with what the API just returned.
     *
     * @param list<array<string,mixed>> $items Hetzner objects with id / name
     */
    public static function sync(int $serviceId, string $type, array $items): bool
    {
        try {
            $keep = [];

            foreach ($items as $item) {
                if (empty($item['id'])) {
                    continue;
                }
                $keep[] = (string) $item['id'];
                self::track($serviceId, $type, $item['id'], (string) ($item['name'] ?? ''));
            }

            $query = Capsule::table('mod_hetznercloud_resources')
                ->where('serviceid', $serviceId)
                ->where('type', $type);

            if ($keep) {
                $query->whereNotIn('resource_id', $keep);
            }

            $query->delete();

            return true;
        } catch (\Exception) {
            return false;
        }
    }
}
