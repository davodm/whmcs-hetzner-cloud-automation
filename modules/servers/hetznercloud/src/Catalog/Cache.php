<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Catalog;

use WHMCS\Database\Capsule;

/**
 * Read-through cache for Hetzner reference data.
 *
 * Stored in mod_hetznercloud_cache so read-only deployments work; falls back
 * to files under cache/ when the table does not exist yet.
 */
final class Cache
{
    private const TABLE = 'mod_hetznercloud_cache';

    /**
     * @param callable():array<mixed> $fresh
     * @return array<mixed>
     */
    public static function remember(string $key, int $ttl, callable $fresh): array
    {
        $stored = self::read($key);

        if ($stored !== null && (time() - $stored['at']) < $ttl) {
            return $stored['value'];
        }

        $value = $fresh();

        if ($value !== []) {
            self::write($key, $value);

            return $value;
        }

        // API hiccup: keep serving the stale copy rather than an empty list.
        return $stored['value'] ?? [];
    }

    /** Drop every cached list, returns how many were removed. */
    public static function clear(): int
    {
        $count = 0;

        if (self::dbReady()) {
            $count += Capsule::table(self::TABLE)->count();
            Capsule::table(self::TABLE)->delete();
        }

        foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }

        return $count;
    }

    /** @return array{at:int,value:array<mixed>}|null */
    private static function read(string $key): ?array
    {
        if (self::dbReady()) {
            $row = Capsule::table(self::TABLE)->where('cache_key', $key)->first();
            $value = $row ? json_decode((string) $row->value, true) : null;

            return is_array($value) && $value !== [] ? ['at' => (int) $row->updated_at, 'value' => $value] : null;
        }

        $file = self::file($key);
        $value = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($value) && $value !== [] ? ['at' => (int) filemtime($file), 'value' => $value] : null;
    }

    /** @param array<mixed> $value */
    private static function write(string $key, array $value): void
    {
        if (self::dbReady()) {
            Capsule::table(self::TABLE)->updateOrInsert(
                ['cache_key' => $key],
                ['value' => json_encode($value), 'updated_at' => time()]
            );

            return;
        }

        @file_put_contents(self::file($key), json_encode($value));
    }

    private static function dbReady(): bool
    {
        try {
            return Capsule::schema()->hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function file(string $key): string
    {
        return self::dir() . '/' . preg_replace('/[^a-z0-9_\-]/i', '_', $key) . '.json';
    }

    private static function dir(): string
    {
        $dir = dirname(__DIR__, 2) . '/cache';

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Keep the cache unreadable over HTTP on hosts that serve modules directly.
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }

        return $dir;
    }
}
