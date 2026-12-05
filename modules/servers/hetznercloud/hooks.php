<?php
/**
 * WHMCS hooks for the Hetzner Cloud module (loaded automatically by WHMCS).
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

// Every cron run: process due background jobs (create finishing, terminate retries).
add_hook('AfterCronJob', 1, function () {
    require_once __DIR__ . '/hetznercloud.php';

    hetznercloud_RunQueue();
});

// Once a day: compare WHMCS with Hetzner, then sync prices and catalog.
add_hook('DailyCronJob', 1, function () {
    require_once __DIR__ . '/hetznercloud.php';

    hetznercloud_DailyReconcile();
    hetznercloud_DailySync();
});
