<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Whmcs;

use LastWall\HetznerCloud\Support\Env;
use WHMCS\Database\Capsule;

/**
 * Module settings: global values (addon config + mod_hetznercloud_settings)
 * and the per-product feature and limit overrides.
 */
final class Settings
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$cache === null) {
            self::$cache = [];

            // Values managed from Addons > Hetzner Cloud (WHMCS stores them here).
            try {
                foreach (Capsule::table('tbladdonmodules')->where('module', 'hetznercloud')->get() as $row) {
                    self::$cache[$row->setting] = $row->value;
                }
            } catch (\Exception) {
                // addon not activated - fine
            }

            try {
                foreach (Capsule::table('mod_hetznercloud_settings')->get() as $row) {
                    self::$cache[$row->setting] = $row->value;
                }
            } catch (\Exception) {
                // table not created yet - fine
            }
        }

        return array_key_exists($key, self::$cache) ? self::$cache[$key] : $default;
    }

    public static function set(string $key, mixed $value): bool
    {
        try {
            Capsule::table('mod_hetznercloud_settings')->updateOrInsert(
                ['setting' => $key],
                ['value' => is_scalar($value) ? (string) $value : json_encode($value)]
            );

            self::forget();

            return true;
        } catch (\Exception $e) {
            Env::log('SetSetting', $key, $e->getMessage());

            return false;
        }
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    /**
     * Every switchable client-area feature. "billable" marks the ones that
     * cost the customer money, so they default to off and are sold through a
     * configurable option instead.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function featureDefinitions(): array
    {
    return [
        'power' => ['label' => 'Power controls', 'group' => 'Server', 'default' => 1],
        'reset_password' => ['label' => 'Reset root password', 'group' => 'Server', 'default' => 1],
        'console' => ['label' => 'noVNC console', 'group' => 'Server', 'default' => 1],
        'rebuild' => ['label' => 'Rebuild / reinstall OS', 'group' => 'Server', 'default' => 1],
        'rescue' => ['label' => 'Rescue mode', 'group' => 'Server', 'default' => 1],
        'iso' => ['label' => 'Mount ISO images', 'group' => 'Server', 'default' => 1],
        'change_plan' => ['label' => 'Change plan link', 'group' => 'Server', 'default' => 1],

        'graphs' => ['label' => 'CPU / disk / network graphs', 'group' => 'Monitoring', 'default' => 1],
        'bandwidth' => ['label' => 'Bandwidth usage', 'group' => 'Monitoring', 'default' => 1],
        'history' => ['label' => 'Task history', 'group' => 'Monitoring', 'default' => 1],

        'backups' => ['label' => 'Show backups', 'group' => 'Data', 'default' => 1],
        'backups_manage' => ['label' => 'Let the client switch backups on/off', 'group' => 'Data', 'default' => 0, 'billable' => true],
        'snapshots' => ['label' => 'Snapshots', 'group' => 'Data', 'default' => 1],
        'volumes' => ['label' => 'Show attached volumes', 'group' => 'Data', 'default' => 1],

        'floating_ips' => ['label' => 'Show floating IPs', 'group' => 'Network', 'default' => 1],
        'floating_ips_order' => ['label' => 'Let the client order floating IPs', 'group' => 'Network', 'default' => 0, 'billable' => true],
        'rdns' => ['label' => 'Reverse DNS (IPv4 + IPv6)', 'group' => 'Network', 'default' => 1],
        'networks' => ['label' => 'Private networks', 'group' => 'Network', 'default' => 1],
        'firewall' => ['label' => 'Firewalls', 'group' => 'Network', 'default' => 1],

        'ssh' => ['label' => 'SSH keys', 'group' => 'Access', 'default' => 1],
        'addons' => ['label' => 'Add-ons / upgrade tab', 'group' => 'Access', 'default' => 1],
    ];
    }

    /**
     * Numeric per-product limits. A null default means "inherit the product setting".
     *
     * @return array<string,array<string,mixed>>
     */
    public static function limitDefinitions(): array
    {
    return [
        'snapshot_limit' => ['label' => 'Snapshots', 'configoption' => 12, 'default' => 3],
        'firewall_limit' => ['label' => 'Firewalls', 'configoption' => 13, 'default' => 2],
        'fw_in_limit' => ['label' => 'Inbound rules per firewall', 'configoption' => 14, 'default' => 10],
        'fw_out_limit' => ['label' => 'Outbound rules per firewall', 'configoption' => 15, 'default' => 20],
        'network_limit' => ['label' => 'Private networks', 'configoption' => 16, 'default' => 1],
        'floating_ip_limit' => ['label' => 'Floating IPs the client may hold', 'configoption' => 9, 'default' => null],
    ];
    }

    /**
     * Saved overrides for a product.
     *
     * @return array{features:array<string,bool>,limits:array<string,int|null>}
     */
    public static function productOverrides(int $productId): array
    {
        $saved = json_decode((string) self::get('product_' . $productId, ''), true);
        $saved = is_array($saved) ? $saved : [];

        $features = [];
        foreach (self::featureDefinitions() as $key => $definition) {
            $features[$key] = array_key_exists($key, $saved['features'] ?? [])
                ? (bool) $saved['features'][$key]
                : (bool) $definition['default'];
        }

        $limits = [];
        foreach (self::limitDefinitions() as $key => $definition) {
            $value = $saved['limits'][$key] ?? null;
            $limits[$key] = ($value === null || $value === '') ? null : max(0, (int) $value);
        }

        return ['features' => $features, 'limits' => $limits];
    }

    /**
     * @param array<string,mixed> $features
     * @param array<string,mixed> $limits
     */
    public static function saveProductOverrides(int $productId, array $features, array $limits): bool
    {
        $clean = ['features' => [], 'limits' => []];

        foreach (self::featureDefinitions() as $key => $definition) {
            $clean['features'][$key] = !empty($features[$key]) ? 1 : 0;
        }

        foreach (self::limitDefinitions() as $key => $definition) {
            $value = $limits[$key] ?? '';
            $clean['limits'][$key] = $value === '' ? null : max(0, (int) $value);
        }

        return self::set('product_' . $productId, json_encode($clean));
    }
}
