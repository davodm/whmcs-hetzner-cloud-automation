<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Whmcs;

use LastWall\HetznerCloud\Resources\Tracker;
use LastWall\HetznerCloud\Support\Env;
use WHMCS\Database\Capsule;

/**
 * tblhosting and custom-field access for one service. The only class besides
 * Settings and Tracker that talks to Capsule.
 */
final class Services
{
    /**
     * Hetzner server id of a service: the serverID custom field first (works
     * with 1.x/2.x installs), then the resource cache.
     *
     * @param array<string,mixed> $params
     */
    public static function serverId(array $params): ?int
    {
        $id = $params['customfields']['serverID'] ?? null;

        if (!$id) {
            foreach (['serverid', 'ServerID', 'Server ID', 'server_id'] as $alias) {
                if (!empty($params['customfields'][$alias])) {
                    $id = $params['customfields'][$alias];
                    break;
                }
            }
        }

        if (!$id && !empty($params['serviceid'])) {
            $id = Tracker::tracked((int) $params['serviceid'], 'server')[0]['resource_id'] ?? null;
        }

        return is_numeric($id) && $id > 0 ? (int) $id : null;
    }

    /** @param array<string,mixed> $params */
    public static function setServerId(array $params, int|string $serverId, string $name = ''): void
    {
        $fieldId = self::customFieldId('serverID', (int) ($params['pid'] ?? 0));

        if ($fieldId) {
            try {
                Capsule::table('tblcustomfieldsvalues')->updateOrInsert(
                    ['fieldid' => $fieldId, 'relid' => (int) $params['serviceid']],
                    ['value' => (string) $serverId]
                );
            } catch (\Exception $e) {
                Env::log('SetServerId', $serverId, $e->getMessage());
            }
        }

        Tracker::track((int) ($params['serviceid'] ?? 0), 'server', $serverId, $name);
    }

    /** @param array<string,mixed> $params */
    public static function clearServerId(array $params): void
    {
        $fieldId = self::customFieldId('serverID', (int) ($params['pid'] ?? 0));

        if (!$fieldId) {
            return;
        }

        try {
            Capsule::table('tblcustomfieldsvalues')
                ->where('fieldid', $fieldId)
                ->where('relid', (int) $params['serviceid'])
                ->update(['value' => '']);
        } catch (\Exception) {
            // non fatal
        }
    }

    /** Product custom field id by name (matched before the "|" separator). */
    public static function customFieldId(string $fieldName, int $productId): ?int
    {
        if (!$productId) {
            return null;
        }

        try {
            $fields = Capsule::table('tblcustomfields')
                ->where('type', 'product')
                ->where('relid', $productId)
                ->get(['id', 'fieldname']);

            foreach ($fields as $field) {
                if (strcasecmp(trim(explode('|', $field->fieldname)[0]), $fieldName) === 0) {
                    return (int) $field->id;
                }
            }
        } catch (\Exception) {
            // fall through
        }

        return null;
    }

    /**
     * tblhosting IP columns for a server. An IPv6-only server has no IPv4, so
     * dedicatedip stays empty and assignedips lists just the IPv6 network.
     *
     * @param list<string> $extra further addresses, e.g. floating IPs
     * @return array{dedicatedip:string,assignedips:string}
     */
    public static function ipColumns(string $ipv4, string $ipv6, array $extra = []): array
    {
        return [
            'dedicatedip' => $ipv4,
            'assignedips' => implode("\n", array_values(array_unique(array_filter([$ipv4, $ipv6, ...$extra])))),
        ];
    }

    /** @param array<string,mixed> $columns tblhosting columns */
    public static function update(int $serviceId, array $columns, string $logAs): void
    {
        try {
            Capsule::table('tblhosting')->where('id', $serviceId)->update($columns);
        } catch (\Exception $e) {
            Env::log($logAs, $serviceId, $e->getMessage());
        }
    }

    /** Store the root credentials on the service (password encrypted by WHMCS). */
    public static function saveRootPassword(int $serviceId, string $password, string $logAs): void
    {
        $encrypted = function_exists('hetznercloud_Encrypt') ? hetznercloud_Encrypt($password) : null;

        if ($encrypted !== null) {
            self::update($serviceId, ['username' => 'root', 'password' => (string) $encrypted], $logAs);
        }
    }

    /**
     * Every service whose product uses this module.
     *
     * @return list<\stdClass>
     */
    public static function moduleServices(): array
    {
        return array_values(Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblproducts.servertype', 'hetznercloud')
            ->get(['tblhosting.id', 'tblhosting.userid', 'tblhosting.packageid', 'tblhosting.domainstatus', 'tblhosting.dedicatedip', 'tblhosting.assignedips'])
            ->all());
    }
}
