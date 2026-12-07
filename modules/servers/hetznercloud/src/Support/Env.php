<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Support;

/**
 * Bridges to WHMCS-provided helpers (module log, language strings). Keeping
 * them behind one class means the rest of src/ never calls a global function.
 */
final class Env
{
    /** Write to Utilities > Logs > Module Log. */
    public static function log(string $action, mixed $request, mixed $response): void
    {
        if (!function_exists('logModuleCall')) {
            return;
        }

        // logModuleCall masks literal strings, not patterns, so collect the secret values themselves.
        $secrets = [];

        foreach ([$request, $response] as $part) {
            if (is_array($part)) {
                array_walk_recursive($part, static function (mixed $value, mixed $key) use (&$secrets): void {
                    if (in_array($key, ['root_password', 'password', 'wss_url'], true) && is_string($value) && $value !== '') {
                        $secrets[] = $value;
                    }
                });
            }
        }

        logModuleCall(
            'hetznercloud',
            $action,
            is_scalar($request) ? (string) $request : json_encode($request),
            is_scalar($response) ? (string) $response : json_encode($response),
            '',
            $secrets
        );
    }

    /** @param array<string,scalar> $vars */
    public static function t(string $key, array $vars = []): string
    {
        return function_exists('hetznercloud_L') ? (string) hetznercloud_L($key, $vars) : $key;
    }
}
