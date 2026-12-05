<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Whmcs;

/**
 * Resolves the effective product / configurable-option settings of a service.
 */
final class ConfigOptions
{
    /**
     * Configurable option first, then the product setting.
     *
     * @param array<string,mixed> $params WHMCS module params
     */
    public static function option(array $params, string $configurableName, string $productKey, mixed $default = ''): mixed
    {
        $options = $params['configoptions'] ?? [];

        if (isset($options[$configurableName]) && $options[$configurableName] !== '') {
            return $options[$configurableName];
        }

        // WHMCS strips the "value|Label" display half already; be tolerant anyway.
        foreach ($options as $key => $value) {
            if (strcasecmp(trim((string) $key), $configurableName) === 0 && $value !== '') {
                return trim(explode('|', (string) $value)[0]);
            }
        }

        $value = $params[$productKey] ?? $default;

        return is_string($value) ? trim(explode('|', $value)[0]) : $value;
    }

    /**
     * All settings for a service in one array.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function resolve(array $params): array
    {
        $yes = static fn (mixed $value): bool => in_array(
            strtolower((string) $value),
            ['on', 'yes', '1', 'true', 'enable', 'enabled'],
            true
        );

        $overrides = Settings::productOverrides((int) ($params['pid'] ?? 0));
        $definitions = Settings::limitDefinitions();

        // Limit precedence: per-product override, then the configurable
        // option / product setting, then the shipped default.
        $limit = static function (string $key, string $configurableName) use ($params, $overrides, $definitions): int {
            if ($overrides['limits'][$key] !== null) {
                return (int) $overrides['limits'][$key];
            }

            $inherited = self::option($params, $configurableName, 'configoption' . $definitions[$key]['configoption'], '');

            if ($inherited !== '' && $inherited !== null) {
                return max(0, (int) $inherited);
            }

            return (int) ($definitions[$key]['default'] ?? 0);
        };

        $provisionedIps = (int) self::option($params, 'Floating IPs', 'configoption9', 0);

        $options = [
            'prefix' => trim((string) ($params['configoption1'] ?? 'vps')),
            'type' => self::option($params, 'Server Type', 'configoption2', 'cx22'),
            'location' => self::option($params, 'Location', 'configoption3', 'fsn1'),
            'image' => self::option($params, 'OS Image', 'configoption4', 'ubuntu-24.04'),
            'backups' => $yes(self::option($params, 'Enable Backup', 'configoption5', '')),
            'automount' => $yes($params['configoption6'] ?? ''),
            'volume_size' => (int) self::option($params, 'Volume Size', 'configoption7', 0),
            'volume_format' => self::option($params, 'Disk Format', 'configoption8', 'ext4'),
            'floating_ips' => $provisionedIps,
            'floating_protocol' => strtolower((string) self::option($params, 'IP Protocol', 'configoption10', 'ipv4')),
            'server_ip' => strtolower((string) self::option($params, 'Server IPs', 'configoption18', 'dual')) === 'ipv6' ? 'ipv6' : 'dual',
            'floating_price' => (float) ($params['configoption11'] ?? 0),
            'snapshot_limit' => $limit('snapshot_limit', 'Snapshot Limit'),
            'firewall_limit' => $limit('firewall_limit', 'Firewall Limit'),
            'fw_in_limit' => $limit('fw_in_limit', 'Inbound Firewall Limit'),
            'fw_out_limit' => $limit('fw_out_limit', 'Outbound Firewall Limit'),
            'network_limit' => $limit('network_limit', 'Network Limit'),
            'floating_ip_limit' => $overrides['limits']['floating_ip_limit'] !== null
                ? (int) $overrides['limits']['floating_ip_limit']
                : $provisionedIps,
        ];

        // Feature switches live in the addon, not in the 24 configoption slots.
        foreach ($overrides['features'] as $key => $enabled) {
            $options['allow_' . $key] = (bool) $enabled;
        }

        return $options;
    }

    /**
     * Valid, unique Hetzner server name for a service.
     *
     * @param array<string,mixed> $params
     * @param array<string,mixed> $options from resolve()
     */
    public static function serverName(array $params, array $options): string
    {
        $serviceId = $params['serviceid'] ?? 0;
        $name = trim((string) ($params['domain'] ?? ''));

        if ($name === '') {
            $prefix = $options['prefix'] !== '' ? $options['prefix'] : 'vps';
            $name = $prefix . '-' . $serviceId;
        }

        $name = strtolower($name);
        $name = (string) preg_replace('/[^a-z0-9\.\-]/', '-', $name);
        $name = trim((string) preg_replace('/-+/', '-', $name), '-.');

        if ($name === '' || !preg_match('/^[a-z0-9]/', $name)) {
            $name = 'vps-' . $serviceId;
        }

        return substr($name, 0, 63);
    }
}
