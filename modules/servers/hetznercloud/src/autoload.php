<?php
/**
 * Minimal PSR-4 autoloader for LastWall\HetznerCloud\ so the module stays a
 * drop-in WHMCS folder with no Composer step.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'LastWall\\HetznerCloud\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
