<?php
/**
 * Hetzner Cloud feature layer.
 *
 * Every function here returns either a normalised result array
 * ['success' => bool, 'message' => string, 'data' => mixed] or plain data.
 * WHMCS entry points live in hetznercloud.php.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/version.php';
require_once __DIR__ . '/api.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/lang.php';

/* =========================================================================
 * Helpers
 * ====================================================================== */

/**
 * Normalised OK/error result.
 */
function hetznercloud_Ok($message = '', $data = null)
{
    return ['success' => true, 'message' => $message, 'data' => $data];
}

function hetznercloud_Fail($message, $data = null)
{
    return ['success' => false, 'message' => $message, 'data' => $data];
}

/**
 * The Hetzner server id belonging to a WHMCS service.
 *
 * Reads the serverID custom field first (backwards compatible with 1.x/2.x
 * installs) and falls back to the resource cache.
 */
function hetznercloud_ServerId($params)
{
    return \LastWall\HetznerCloud\Whmcs\Services::serverId((array) $params);
}

/**
 * Persist the Hetzner server id on the service.
 */
function hetznercloud_SetServerId($params, $serverId, $name = '')
{
    \LastWall\HetznerCloud\Whmcs\Services::setServerId((array) $params, $serverId, (string) $name);
}

/**
 * Look up a product custom field id by name (matching before the "|" separator).
 */
function hetznercloud_CustomFieldId($fieldName, $productId)
{
    return \LastWall\HetznerCloud\Whmcs\Services::customFieldId((string) $fieldName, (int) $productId);
}

/**
 * Resolve a configurable option, falling back to the product setting.
 */
function hetznercloud_Option($params, $configurableName, $productKey, $default = '')
{
    return \LastWall\HetznerCloud\Whmcs\ConfigOptions::option((array) $params, $configurableName, $productKey, $default);
}

/**
 * All product/configurable settings for a service in one array.
 */
function hetznercloud_Options($params)
{
    return \LastWall\HetznerCloud\Whmcs\ConfigOptions::resolve((array) $params);
}

/**
 * Build a valid, unique Hetzner server name.
 */
function hetznercloud_BuildServerName($params, $options)
{
    return \LastWall\HetznerCloud\Whmcs\ConfigOptions::serverName((array) $params, (array) $options);
}

/**
 * Fetch the server object (memoised per request).
 */
function hetznercloud_Server($params, $refresh = false)
{
    static $cache = [];

    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return null;
    }

    if (!$refresh && isset($cache[$serverId])) {
        return $cache[$serverId];
    }

    $response = hetznercloud_Request($params, 'GET', "servers/{$serverId}");

    if (!$response['success'] || empty($response['data']['server'])) {
        $cache[$serverId] = null;
        return null;
    }

    $cache[$serverId] = $response['data']['server'];

    return $cache[$serverId];
}

/**
 * Map a Hetzner status onto a label + colour token used by the UI.
 */
function hetznercloud_StatusInfo($status)
{
    $map = [
        'running' => ['ok', 'status_running'],
        'off' => ['off', 'status_off'],
        'starting' => ['busy', 'status_starting'],
        'stopping' => ['busy', 'status_stopping'],
        'initializing' => ['busy', 'status_initializing'],
        'migrating' => ['busy', 'status_migrating'],
        'rebuilding' => ['busy', 'status_rebuilding'],
        'deleting' => ['bad', 'status_deleting'],
        'unknown' => ['muted', 'status_unknown'],
    ];

    [$tone, $key] = $map[$status] ?? ['muted', 'status_unknown'];

    return [
        'status' => $status,
        'tone' => $tone,
        'label' => hetznercloud_L($key),
    ];
}

/**
 * Human readable byte size.
 */
function hetznercloud_FormatBytes($bytes, $decimals = 2)
{
    $bytes = (float) $bytes;

    if ($bytes <= 0) {
        return '0 B';
    }

    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

    return round($bytes / pow(1024, $power), $decimals) . ' ' . $units[$power];
}

/* =========================================================================
 * Provisioning
 * ====================================================================== */

/**
 * Create the server plus every extra the product asks for.
 */
function hetznercloud_Provision($params)
{
    hetznercloud_InstallTables();

    // Without the serverID custom field the id has nowhere to live, so create
    // the required fields up front unless an admin turned that off.
    if (hetznercloud_Setting('auto_setup', 'on') === 'on' && !empty($params['pid'])) {
        require_once __DIR__ . '/setup.php';
        hetznercloud_EnsureCustomFields($params['pid']);
    }

    return hetznercloud_Provisioner($params)->create()->toArray();
}

/**
 * Create a Hetzner SSH key from the customer's order field, if present.
 */
function hetznercloud_ImportOrderSshKey($params)
{
    return (new \LastWall\HetznerCloud\Resources\SshKeys(hetznercloud_Client($params), (array) $params))->importFromOrder();
}

/**
 * Lifecycle service for one WHMCS service.
 */
function hetznercloud_Provisioner($params)
{
    $client = hetznercloud_Client($params);

    return new \LastWall\HetznerCloud\Provision\Provisioner(
        $client,
        new \LastWall\HetznerCloud\Catalog\Catalog($client),
        (array) $params
    );
}

/**
 * Background jobs the cron worker can run. A handler returns null on success
 * or an error string, which makes the worker retry with backoff.
 */
function hetznercloud_QueueHandlers()
{
    return [
        'finish_create' => function (array $payload) {
            $params = (array) $payload['params'];
            $provisioner = hetznercloud_Provisioner($params);

            // Short wait: the cron run must stay quick, backoff covers the rest.
            $action = (int) ($payload['action_id'] ?? 0);
            if ($action && !hetznercloud_Client($params)->waitAction($action, 25)) {
                return 'server create action has not finished yet';
            }

            $provisioner->finishCreate(0, (array) $payload['options']);

            return null;
        },
        'terminate' => function (array $payload) {
            $params = (array) $payload['params'];
            $result = hetznercloud_Provisioner($params)->terminate();

            if ($result !== 'success') {
                return $result;
            }

            logActivity("Hetzner Cloud: background terminate finished for service #{$params['serviceid']}. "
                . 'The server and its extras are gone; mark the service Terminated in WHMCS if it is not already.');

            return null;
        },
    ];
}

/**
 * Run due jobs (AfterCronJob).
 */
function hetznercloud_RunQueue($limit = 10)
{
    hetznercloud_InstallTables();

    return (new \LastWall\HetznerCloud\Queue\Worker(hetznercloud_QueueHandlers()))->run((int) $limit);
}

/**
 * Daily reconcile (DailyCronJob). Stores the report for the admin page and
 * logs a line when something needs attention.
 */
function hetznercloud_DailyReconcile()
{
    hetznercloud_InstallTables();

    $report = (new \LastWall\HetznerCloud\Provision\Reconciler(hetznercloud_Client()))
        ->run(hetznercloud_Setting('reconcile_repair', '') === 'on');

    hetznercloud_SetSetting('last_reconcile', json_encode($report));

    $problems = count(array_filter($report['findings'], fn ($f) => !$f['fixed']));
    if (!$report['ok']) {
        logActivity('Hetzner Cloud: daily reconcile could not list servers: ' . $report['error']);
    } elseif ($problems) {
        logActivity("Hetzner Cloud: daily reconcile found {$problems} problem(s). See Addons > Hetzner Cloud > Status.");
    }

    \LastWall\HetznerCloud\Queue\Queue::purge();

    return $report;
}

/**
 * Sync WHMCS prices with Hetzner's list. $apply=false only reports.
 */
function hetznercloud_SyncPrices($apply = false)
{
    hetznercloud_InstallTables();
    \LastWall\HetznerCloud\Catalog\Cache::clear();

    $maxPct = (float) hetznercloud_Setting('price_apply_max_pct', 25);

    return (new \LastWall\HetznerCloud\Sync\PriceSync(hetznercloud_Catalog()))->run((bool) $apply, $maxPct);
}

/**
 * Refresh the catalog and stop offering retired items. $addNew also adds
 * newly listed plans/images to every product's configurable options.
 */
function hetznercloud_SyncCatalog($apply = false, $addNew = false)
{
    hetznercloud_InstallTables();
    \LastWall\HetznerCloud\Catalog\Cache::clear();

    $report = (new \LastWall\HetznerCloud\Sync\CatalogSync(hetznercloud_Catalog()))->run((bool) $apply);

    if ($report['ok'] && $apply && $addNew) {
        foreach (hetznercloud_ModuleProducts() as $product) {
            hetznercloud_GenerateConfigOptions((int) $product->id);
        }
    }

    return $report;
}

/**
 * Daily: log what changed so an administrator notices without opening the addon.
 */
function hetznercloud_DailySync()
{
    $prices = hetznercloud_SyncPrices(hetznercloud_Setting('price_sync_auto', '') === 'on');
    $alertPct = (float) hetznercloud_Setting('price_alert_pct', 10);

    foreach ($prices['changes'] as $change) {
        if (abs($change['pct']) >= $alertPct || $change['held']) {
            logActivity(sprintf(
                'Hetzner Cloud: price of %s moved %+.1f%% (%.2f -> %.2f EUR net)%s.',
                $change['key'], $change['pct'], $change['old'], $change['new'],
                $change['applied'] ? ', WHMCS prices updated' : ($change['held'] ? ', held for review' : ', not applied')
            ));
        }
    }

    $catalog = hetznercloud_SyncCatalog(true);
    foreach ($catalog['removed'] as $kind => $names) {
        logActivity("Hetzner Cloud: retired {$kind}: " . implode(', ', $names) . '. Hidden from new orders.');
    }

    hetznercloud_SetSetting('last_sync', json_encode(['at' => time(), 'prices' => $prices, 'catalog' => $catalog]));
}

/**
 * Floating IPs of one WHMCS service.
 */
function hetznercloud_FloatingIps($params)
{
    return new \LastWall\HetznerCloud\Resources\FloatingIps(hetznercloud_Client($params), (array) $params);
}

/**
 * Primary IPs attached to (or labelled for) one WHMCS service.
 */
function hetznercloud_PrimaryIps($params)
{
    return new \LastWall\HetznerCloud\Resources\PrimaryIps(hetznercloud_Client($params), (array) $params);
}

/**
 * Ownership / cleanup helper for everything the service owns at Hetzner.
 */
function hetznercloud_Owned($params)
{
    return new \LastWall\HetznerCloud\Resources\Owned(
        hetznercloud_Client($params),
        (int) ($params['serviceid'] ?? 0),
        hetznercloud_ServerId($params)
    );
}

/**
 * Resources still labelled as belonging to the service.
 *
 * @return string[]
 */
function hetznercloud_RemainingResources($params)
{
    return hetznercloud_Owned($params)->remaining();
}

/**
 * Delete everything this service owns at Hetzner except the server itself.
 *
 * @return string[] errors; empty when every delete succeeded
 */
function hetznercloud_DestroyResources($params)
{
    return hetznercloud_Owned($params)->destroyAll();
}

/* =========================================================================
 * Power & basic server operations
 * ====================================================================== */

/**
 * poweron | poweroff | shutdown | reboot | reset
 */
function hetznercloud_PowerAction($params, $action)
{
    $allowed = ['poweron', 'poweroff', 'shutdown', 'reboot', 'reset'];

    if (!in_array($action, $allowed, true)) {
        return hetznercloud_Fail('Unsupported power action.');
    }

    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Action($params, $serverId, $action);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'), $response['data'])
        : hetznercloud_Fail($response['message']);
}

/**
 * Reset the root password and store it back on the WHMCS service.
 */
function hetznercloud_ResetRootPassword($params)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Action($params, $serverId, 'reset_password');

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $password = $response['data']['root_password'] ?? '';

    if ($password) {
        try {
            Capsule::table('tblhosting')
                ->where('id', (int) $params['serviceid'])
                ->update(['username' => 'root', 'password' => (string) hetznercloud_Encrypt($password)]);
        } catch (\Exception $e) {
            hetznercloud_LogCall('ResetPassword/Save', $params['serviceid'], $e->getMessage());
        }
    }

    return hetznercloud_Ok(hetznercloud_L('password_reset_done'), ['password' => $password]);
}

/**
 * Rebuild from an image (or a snapshot id).
 */
function hetznercloud_Rebuild($params, $image)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    if ($image === '' || $image === null) {
        return hetznercloud_Fail(hetznercloud_L('select_os'));
    }

    // A mounted ISO takes boot priority and would boot the installer instead of the fresh image.
    if (!empty(hetznercloud_Server($params, true)['iso'])) {
        $detach = hetznercloud_Action($params, $serverId, 'detach_iso');

        if ($detach['success'] && !empty($detach['data']['action']['id'])) {
            hetznercloud_WaitAction($params, $detach['data']['action']['id'], 30);
        }
    }

    $response = hetznercloud_Action($params, $serverId, 'rebuild', ['image' => $image]);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    if (!empty($response['data']['root_password'])) {
        try {
            Capsule::table('tblhosting')
                ->where('id', (int) $params['serviceid'])
                ->update(['username' => 'root', 'password' => (string) hetznercloud_Encrypt($response['data']['root_password'])]);
        } catch (\Exception $e) {
            hetznercloud_LogCall('Rebuild/Save', $params['serviceid'], $e->getMessage());
        }
    }

    return hetznercloud_Ok(hetznercloud_L('rebuild_started'), [
        'password' => $response['data']['root_password'] ?? '',
    ]);
}

/**
 * Change the server type. Hetzner requires the server to be off.
 */
function hetznercloud_ChangeType($params, $type, $upgradeDisk = false)
{
    return hetznercloud_Provisioner($params)->changeType((string) $type, (bool) $upgradeDisk)->toArray();
}

/**
 * Rescue mode.
 */
function hetznercloud_Rescue($params, $enable, $type = 'linux64')
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    if (!$enable) {
        $response = hetznercloud_Action($params, $serverId, 'disable_rescue');

        return $response['success']
            ? hetznercloud_Ok(hetznercloud_L('success'))
            : hetznercloud_Fail($response['message']);
    }

    $body = ['type' => in_array($type, ['linux64', 'linux32'], true) ? $type : 'linux64'];

    // Deploy any SSH keys the customer stored, so rescue is key-accessible too.
    $keys = hetznercloud_ListSshKeys($params);
    if ($keys['success'] && $keys['data']) {
        $body['ssh_keys'] = array_column($keys['data'], 'id');
    }

    $response = hetznercloud_Action($params, $serverId, 'enable_rescue', $body);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    return hetznercloud_Ok(hetznercloud_L('rescue_reboot_hint'), [
        'password' => $response['data']['root_password'] ?? '',
    ]);
}

/**
 * Reverse DNS for a server IP.
 */
function hetznercloud_SetServerRdns($params, $ip, $hostname)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Action($params, $serverId, 'change_dns_ptr', [
        'ip' => $ip,
        'dns_ptr' => $hostname !== '' ? $hostname : null,
    ]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('rdns_saved'))
        : hetznercloud_Fail($response['message']);
}

/**
 * Task history for the server.
 */
function hetznercloud_History($params, $limit = 40)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Request($params, 'GET', "servers/{$serverId}/actions", null, [
        'sort' => 'started:desc',
        'per_page' => min(50, max(1, (int) $limit)),
    ]);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $actions = [];
    foreach ((array) ($response['data']['actions'] ?? []) as $action) {
        $actions[] = [
            'id' => $action['id'],
            'command' => $action['command'],
            'status' => $action['status'],
            'progress' => $action['progress'] ?? 0,
            'started' => $action['started'] ?? null,
            'finished' => $action['finished'] ?? null,
            'error' => $action['error']['message'] ?? '',
        ];
    }

    return hetznercloud_Ok('', $actions);
}

/* =========================================================================
 * Metrics & bandwidth
 * ====================================================================== */

/**
 * The full metric dashboard in one API call.
 *
 * Hetzner accepts a comma separated type list, so CPU, disk and network all
 * arrive together. Each chart carries exactly one unit - never two scales on
 * one plot - and the series order fixes the colour each series gets.
 *
 * @param int $minutes Window length in minutes (30 minutes to 30 days)
 */
function hetznercloud_Metrics($params, $minutes = 1440)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $minutes = max(30, min(43200, (int) $minutes));
    $end = time();
    $start = $end - ($minutes * 60);

    $response = hetznercloud_Request($params, 'GET', "servers/{$serverId}/metrics", null, [
        'type' => 'cpu,disk,network',
        'start' => gmdate('c', $start),
        'end' => gmdate('c', $end),
    ]);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $metrics = (array) ($response['data']['metrics'] ?? []);
    $series = (array) ($metrics['time_series'] ?? []);

    /** Turn one Hetzner time series into Chart.js points. */
    $points = function ($key) use ($series) {
        if (empty($series[$key]['values'])) {
            return [];
        }

        $data = [];
        foreach ($series[$key]['values'] as $point) {
            $data[] = [
                'x' => (int) round((float) $point[0]) * 1000,
                'y' => round((float) $point[1], 3),
            ];
        }

        return $data;
    };

    $definitions = [
        [
            'key' => 'cpu',
            'title' => hetznercloud_L('cpu_usage'),
            'unit' => 'percent',
            'series' => [['label' => hetznercloud_L('cpu_usage'), 'key' => 'cpu']],
        ],
        [
            'key' => 'net_bandwidth',
            'title' => hetznercloud_L('network_traffic'),
            'unit' => 'bytes',
            'series' => [
                ['label' => hetznercloud_L('inbound'), 'key' => 'network.0.bandwidth.in'],
                ['label' => hetznercloud_L('outbound'), 'key' => 'network.0.bandwidth.out'],
            ],
        ],
        [
            'key' => 'disk_bandwidth',
            'title' => hetznercloud_L('disk_io'),
            'unit' => 'bytes',
            'series' => [
                ['label' => hetznercloud_L('read'), 'key' => 'disk.0.bandwidth.read'],
                ['label' => hetznercloud_L('write'), 'key' => 'disk.0.bandwidth.write'],
            ],
        ],
        [
            'key' => 'net_packets',
            'title' => hetznercloud_L('network_packets'),
            'unit' => 'pps',
            'series' => [
                ['label' => hetznercloud_L('inbound'), 'key' => 'network.0.pps.in'],
                ['label' => hetznercloud_L('outbound'), 'key' => 'network.0.pps.out'],
            ],
        ],
        [
            'key' => 'disk_iops',
            'title' => hetznercloud_L('disk_iops'),
            'unit' => 'iops',
            'series' => [
                ['label' => hetznercloud_L('read'), 'key' => 'disk.0.iops.read'],
                ['label' => hetznercloud_L('write'), 'key' => 'disk.0.iops.write'],
            ],
        ],
    ];

    $charts = [];

    foreach ($definitions as $definition) {
        $seriesOut = [];

        foreach ($definition['series'] as $entry) {
            $data = $points($entry['key']);

            if (!$data) {
                continue;
            }

            $seriesOut[] = ['label' => $entry['label'], 'data' => $data];
        }

        if (!$seriesOut) {
            continue;
        }

        $charts[] = [
            'key' => $definition['key'],
            'title' => $definition['title'],
            'unit' => $definition['unit'],
            'series' => $seriesOut,
        ];
    }

    return hetznercloud_Ok('', [
        'charts' => $charts,
        'start' => $start,
        'end' => $end,
        'step' => (float) ($metrics['step'] ?? 0),
    ]);
}

/**
 * Traffic counters from the server object.
 */
function hetznercloud_Bandwidth($params)
{
    $server = hetznercloud_Server($params);

    if (!$server) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $included = (float) ($server['included_traffic'] ?? 0);
    $out = (float) ($server['outgoing_traffic'] ?? 0);
    $in = (float) ($server['ingoing_traffic'] ?? 0);
    $used = $out; // Hetzner only bills outgoing traffic.

    return hetznercloud_Ok('', [
        'included' => $included,
        'included_h' => hetznercloud_FormatBytes($included),
        'outgoing' => $out,
        'outgoing_h' => hetznercloud_FormatBytes($out),
        'incoming' => $in,
        'incoming_h' => hetznercloud_FormatBytes($in),
        'used' => $used,
        'used_h' => hetznercloud_FormatBytes($used),
        'remaining' => max(0, $included - $used),
        'remaining_h' => hetznercloud_FormatBytes(max(0, $included - $used)),
        'percent' => $included > 0 ? min(100, round(($used / $included) * 100, 1)) : 0,
    ]);
}

/* =========================================================================
 * Console
 * ====================================================================== */

/**
 * Request a noVNC session and return the local console URL.
 */
function hetznercloud_Console($params)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Action($params, $serverId, 'request_console');

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $wss = $response['data']['wss_url'] ?? '';
    $password = $response['data']['password'] ?? '';

    if (!$wss || !$password) {
        return hetznercloud_Fail('Hetzner did not return a console session.');
    }

    // The credentials stay server-side; the browser only gets a service id.
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $_SESSION['hetznercloud_console'][(int) $params['serviceid']] = [
        'host' => $wss,
        'password' => $password,
        'name' => $params['domain'] ?: ('server-' . $serverId),
        'expires' => time() + 600,
    ];

    // Relative to the module directory: the caller knows whether it is rendering
    // in the client area or under /admin/ and prefixes accordingly.
    return hetznercloud_Ok('', [
        'path' => 'console.php?service=' . (int) $params['serviceid'],
    ]);
}

/* =========================================================================
 * Images: backups & snapshots
 * ====================================================================== */

/**
 * List images of a type belonging to this server/service.
 *
 * @param string $type snapshot|backup
 */
function hetznercloud_ListImages($params, $type)
{
    $serverId = hetznercloud_ServerId($params);
    $query = ['type' => $type, 'sort' => 'created:desc'];

    if ($type === 'backup') {
        if (!$serverId) {
            return hetznercloud_Ok('', []);
        }
        $query['bound_to'] = $serverId;
    } else {
        $query['label_selector'] = hetznercloud_LabelSelector($params['serviceid'] ?? 0);
    }

    $result = hetznercloud_Collection($params, 'images', 'images', $query);

    if (!$result['success']) {
        return hetznercloud_Fail($result['message']);
    }

    $images = [];
    foreach ($result['items'] as $image) {
        $images[] = [
            'id' => $image['id'],
            'description' => $image['description'] ?: ('#' . $image['id']),
            'type' => $image['type'],
            'status' => $image['status'],
            'created' => $image['created'] ?? '',
            'size' => round((float) ($image['image_size'] ?? 0), 2),
            'disk_size' => $image['disk_size'] ?? 0,
            'protected' => !empty($image['protection']['delete']),
        ];
    }

    if ($type === 'snapshot') {
        hetznercloud_SyncResources($params['serviceid'] ?? 0, 'snapshot', array_map(function ($i) {
            return ['id' => $i['id'], 'name' => $i['description']];
        }, $images));
    }

    return hetznercloud_Ok('', $images);
}

/**
 * Take a snapshot, honouring the product's snapshot limit.
 */
function hetznercloud_CreateSnapshot($params, $description = '')
{
    $serverId = hetznercloud_ServerId($params);
    $options = hetznercloud_Options($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $existing = hetznercloud_ListImages($params, 'snapshot');
    $count = $existing['success'] ? count($existing['data']) : 0;

    if ($options['snapshot_limit'] > 0 && $count >= $options['snapshot_limit']) {
        return hetznercloud_Fail(hetznercloud_L('limit_reached', ['limit' => $options['snapshot_limit']]));
    }

    if ($options['snapshot_limit'] <= 0) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $description = trim($description) !== ''
        ? trim($description)
        : ('snapshot-' . date('Y-m-d-His'));

    $response = hetznercloud_Action($params, $serverId, 'create_image', [
        'description' => mb_substr($description, 0, 100),
        'type' => 'snapshot',
        'labels' => hetznercloud_Labels($params),
    ]);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $image = $response['data']['image'] ?? [];
    if (!empty($image['id'])) {
        hetznercloud_TrackResource($params['serviceid'] ?? 0, 'snapshot', $image['id'], $description);
    }

    return hetznercloud_Ok(hetznercloud_L('success'), $image);
}

/**
 * Delete a snapshot owned by this service.
 */
function hetznercloud_DeleteImage($params, $imageId)
{
    if (!hetznercloud_OwnsResource($params, 'images', $imageId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $response = hetznercloud_Request($params, 'DELETE', "images/{$imageId}");

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    hetznercloud_UntrackResource('snapshot', $imageId);

    return hetznercloud_Ok(hetznercloud_L('success'));
}

/**
 * Restore a snapshot or backup onto the server (a rebuild from that image).
 */
function hetznercloud_RestoreImage($params, $imageId)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Request($params, 'GET', "images/{$imageId}");

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $image = $response['data']['image'] ?? [];
    $boundTo = $image['bound_to'] ?? null;
    $labelService = (int) ($image['labels']['whmcs_service'] ?? 0);

    if ((int) $boundTo !== (int) $serverId && $labelService !== (int) ($params['serviceid'] ?? -1)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    return hetznercloud_Rebuild($params, (string) $imageId);
}

/**
 * Automatic backups on/off.
 */
function hetznercloud_Backups($params, $enable)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Action($params, $serverId, $enable ? 'enable_backup' : 'disable_backup');

    return $response['success']
        ? hetznercloud_Ok($enable ? hetznercloud_L('backups_enabled') : hetznercloud_L('backups_disabled'))
        : hetznercloud_Fail($response['message']);
}

/* =========================================================================
 * ISO
 * ====================================================================== */

function hetznercloud_AttachIso($params, $iso)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    if ($iso === '') {
        return hetznercloud_Fail('No ISO selected.');
    }

    // ISOs are architecture specific; Hetzner would accept a mismatch and leave an unbootable disc.
    $architecture = hetznercloud_Server($params)['server_type']['architecture'] ?? null;
    foreach (hetznercloud_Isos($params) as $candidate) {
        if (in_array($iso, [$candidate['name'], (string) $candidate['id']], true)
            && $candidate['architecture'] && $architecture && $candidate['architecture'] !== $architecture) {
            return hetznercloud_Fail(hetznercloud_L('iso_arch_mismatch'));
        }
    }

    // Hetzner detaches a previously mounted ISO by itself.
    $response = hetznercloud_Action($params, $serverId, 'attach_iso', ['iso' => $iso]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('iso_mounted_notice'))
        : hetznercloud_Fail($response['message']);
}

function hetznercloud_DetachIso($params)
{
    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $response = hetznercloud_Action($params, $serverId, 'detach_iso');

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

/* =========================================================================
 * Floating IPs
 * ====================================================================== */

function hetznercloud_ListFloatingIps($params)
{
    return hetznercloud_FloatingIps($params)->list()->toArray();
}

function hetznercloud_CreateFloatingIp($params, $type = 'ipv4')
{
    return hetznercloud_FloatingIps($params)->create((string) $type)->toArray();
}

/**
 * Customer-initiated floating IP order, limited by the product setting.
 */
function hetznercloud_OrderFloatingIp($params, $type = 'ipv4')
{
    $options = hetznercloud_Options($params);
    $current = hetznercloud_ListFloatingIps($params);
    $count = $current['success'] ? count($current['data']) : 0;

    if (empty($options['allow_floating_ips_order']) || $options['floating_ip_limit'] <= 0) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    if ($count >= $options['floating_ip_limit']) {
        return hetznercloud_Fail(hetznercloud_L('limit_reached', ['limit' => $options['floating_ip_limit']]));
    }

    if ($options['floating_protocol'] !== 'both' && $type !== $options['floating_protocol']) {
        $type = $options['floating_protocol'];
    }

    return hetznercloud_CreateFloatingIp($params, $type);
}

function hetznercloud_DeleteFloatingIp($params, $ipId)
{
    if (!hetznercloud_OwnsResource($params, 'floating_ips', $ipId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $removed = hetznercloud_RemoveFloatingIp($params, $ipId);

    if (!$removed['success']) {
        return $removed;
    }

    hetznercloud_UntrackResource('floating_ip', $ipId);

    return hetznercloud_Ok(hetznercloud_L('success'));
}

/**
 * Unassign a floating IP and wait for Hetzner to finish before deleting it.
 *
 * Since May 2026 DELETE on an assigned IP fails with must_be_unassigned, and
 * unassign is asynchronous, so firing both back to back races.
 */
function hetznercloud_RemoveFloatingIp($params, $ipId)
{
    $error = hetznercloud_Owned($params)->removeFloatingIp($ipId);

    return $error === null ? hetznercloud_Ok() : hetznercloud_Fail($error);
}

function hetznercloud_AssignFloatingIp($params, $ipId, $assign = true)
{
    if (!hetznercloud_OwnsResource($params, 'floating_ips', $ipId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    if (!$assign) {
        $response = hetznercloud_Request($params, 'POST', "floating_ips/{$ipId}/actions/unassign");
    } else {
        $serverId = hetznercloud_ServerId($params);
        if (!$serverId) {
            return hetznercloud_Fail(hetznercloud_L('server_missing'));
        }
        $response = hetznercloud_Request($params, 'POST', "floating_ips/{$ipId}/actions/assign", [
            'server' => (int) $serverId,
        ]);
    }

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

function hetznercloud_FloatingIpRdns($params, $ipId, $ip, $hostname)
{
    if (!hetznercloud_OwnsResource($params, 'floating_ips', $ipId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $response = hetznercloud_Request($params, 'POST', "floating_ips/{$ipId}/actions/change_dns_ptr", [
        'ip' => $ip,
        'dns_ptr' => $hostname !== '' ? $hostname : null,
    ]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('rdns_saved'))
        : hetznercloud_Fail($response['message']);
}

/* =========================================================================
 * Primary IPs
 * ====================================================================== */

function hetznercloud_ListPrimaryIps($params)
{
    return hetznercloud_PrimaryIps($params)->list()->toArray();
}

function hetznercloud_PrimaryIpRdns($params, $ipId, $hostname)
{
    return hetznercloud_PrimaryIps($params)->setDnsPtr((int) $ipId, (string) $hostname)->toArray();
}

function hetznercloud_AssignPrimaryIp($params, $ipId, $assign = true)
{
    return hetznercloud_PrimaryIps($params)->assign((int) $ipId, (bool) $assign)->toArray();
}

/* =========================================================================
 * Firewalls
 * ====================================================================== */

function hetznercloud_ListFirewalls($params)
{
    $result = hetznercloud_Collection($params, 'firewalls', 'firewalls', [
        'label_selector' => hetznercloud_LabelSelector($params['serviceid'] ?? 0),
    ]);

    if (!$result['success']) {
        return hetznercloud_Fail($result['message']);
    }

    $serverId = hetznercloud_ServerId($params);
    $firewalls = [];

    foreach ($result['items'] as $firewall) {
        $applied = false;
        foreach ((array) ($firewall['applied_to'] ?? []) as $resource) {
            if (($resource['type'] ?? '') === 'server' && (int) ($resource['server']['id'] ?? 0) === (int) $serverId) {
                $applied = true;
            }
        }

        $firewalls[] = [
            'id' => $firewall['id'],
            'name' => $firewall['name'],
            'applied' => $applied,
            'rules' => array_map(function ($rule) {
                return [
                    'direction' => $rule['direction'],
                    'protocol' => $rule['protocol'],
                    'port' => $rule['port'] ?? '',
                    'source_ips' => $rule['source_ips'] ?? [],
                    'destination_ips' => $rule['destination_ips'] ?? [],
                    'description' => $rule['description'] ?? '',
                ];
            }, (array) ($firewall['rules'] ?? [])),
        ];
    }

    hetznercloud_SyncResources($params['serviceid'] ?? 0, 'firewall', array_map(function ($f) {
        return ['id' => $f['id'], 'name' => $f['name']];
    }, $firewalls));

    return hetznercloud_Ok('', $firewalls);
}

function hetznercloud_CreateFirewall($params, $name, $applyToServer = true)
{
    $options = hetznercloud_Options($params);

    if ($options['firewall_limit'] <= 0) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $existing = hetznercloud_ListFirewalls($params);
    if ($existing['success'] && count($existing['data']) >= $options['firewall_limit']) {
        return hetznercloud_Fail(hetznercloud_L('limit_reached', ['limit' => $options['firewall_limit']]));
    }

    $name = hetznercloud_SafeName($name, 'firewall-' . ($params['serviceid'] ?? 0));

    $body = [
        'name' => $name,
        'labels' => hetznercloud_Labels($params),
        'rules' => [],
    ];

    $serverId = hetznercloud_ServerId($params);
    if ($applyToServer && $serverId) {
        $body['apply_to'] = [['type' => 'server', 'server' => ['id' => (int) $serverId]]];
    }

    $response = hetznercloud_Request($params, 'POST', 'firewalls', $body);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $firewall = $response['data']['firewall'] ?? [];
    if (!empty($firewall['id'])) {
        hetznercloud_TrackResource($params['serviceid'] ?? 0, 'firewall', $firewall['id'], $name);
    }

    return hetznercloud_Ok(hetznercloud_L('success'), $firewall);
}

/**
 * Replace the rule set of a firewall, enforcing the per-direction limits.
 *
 * @param array $rules [{direction, protocol, port, source_ips[], destination_ips[], description}]
 */
function hetznercloud_SetFirewallRules($params, $firewallId, array $rules)
{
    if (!hetznercloud_OwnsResource($params, 'firewalls', $firewallId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $options = hetznercloud_Options($params);
    $clean = [];
    $counts = ['in' => 0, 'out' => 0];

    foreach ($rules as $rule) {
        $direction = ($rule['direction'] ?? 'in') === 'out' ? 'out' : 'in';
        $protocol = strtolower($rule['protocol'] ?? 'tcp');

        if (!in_array($protocol, ['tcp', 'udp', 'icmp', 'esp', 'gre'], true)) {
            continue;
        }

        $counts[$direction]++;

        if ($direction === 'in' && $options['fw_in_limit'] > 0 && $counts['in'] > $options['fw_in_limit']) {
            return hetznercloud_Fail(hetznercloud_L('limit_reached', ['limit' => $options['fw_in_limit']]));
        }
        if ($direction === 'out' && $options['fw_out_limit'] > 0 && $counts['out'] > $options['fw_out_limit']) {
            return hetznercloud_Fail(hetznercloud_L('limit_reached', ['limit' => $options['fw_out_limit']]));
        }

        $entry = [
            'direction' => $direction,
            'protocol' => $protocol,
            'description' => mb_substr((string) ($rule['description'] ?? ''), 0, 255),
        ];

        if (in_array($protocol, ['tcp', 'udp'], true)) {
            $port = trim((string) ($rule['port'] ?? ''));
            if ($port === '' || !preg_match('/^(any|\d{1,5}(-\d{1,5})?)$/', $port)) {
                continue;
            }
            $entry['port'] = $port;
        }

        $ips = array_values(array_filter(array_map('trim', (array) ($rule['ips'] ?? $rule['source_ips'] ?? $rule['destination_ips'] ?? []))));
        $ips = array_filter($ips, function ($cidr) {
            return (bool) preg_match('#^[0-9a-f:.]+/\d{1,3}$#i', $cidr);
        });

        if (!$ips) {
            $ips = $direction === 'in' ? ['0.0.0.0/0', '::/0'] : ['0.0.0.0/0', '::/0'];
        }

        if ($direction === 'in') {
            $entry['source_ips'] = array_values($ips);
        } else {
            $entry['destination_ips'] = array_values($ips);
        }

        $clean[] = $entry;
    }

    $response = hetznercloud_Request($params, 'POST', "firewalls/{$firewallId}/actions/set_rules", [
        'rules' => $clean,
    ]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

function hetznercloud_ApplyFirewall($params, $firewallId, $apply = true)
{
    if (!hetznercloud_OwnsResource($params, 'firewalls', $firewallId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $resource = [['type' => 'server', 'server' => ['id' => (int) $serverId]]];

    $response = $apply
        ? hetznercloud_Request($params, 'POST', "firewalls/{$firewallId}/actions/apply_to_resources", ['apply_to' => $resource])
        : hetznercloud_Request($params, 'POST', "firewalls/{$firewallId}/actions/remove_from_resources", ['remove_from' => $resource]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

function hetznercloud_DeleteFirewall($params, $firewallId)
{
    if (!hetznercloud_OwnsResource($params, 'firewalls', $firewallId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    hetznercloud_ApplyFirewall($params, $firewallId, false);
    $response = hetznercloud_Request($params, 'DELETE', "firewalls/{$firewallId}");

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    hetznercloud_UntrackResource('firewall', $firewallId);

    return hetznercloud_Ok(hetznercloud_L('success'));
}

/* =========================================================================
 * Private networks
 * ====================================================================== */

function hetznercloud_ListNetworks($params)
{
    $result = hetznercloud_Collection($params, 'networks', 'networks', [
        'label_selector' => hetznercloud_LabelSelector($params['serviceid'] ?? 0),
    ]);

    if (!$result['success']) {
        return hetznercloud_Fail($result['message']);
    }

    $serverId = hetznercloud_ServerId($params);
    $networks = [];

    foreach ($result['items'] as $network) {
        $attached = in_array((int) $serverId, array_map('intval', (array) ($network['servers'] ?? [])), true);

        $networks[] = [
            'id' => $network['id'],
            'name' => $network['name'],
            'ip_range' => $network['ip_range'],
            'attached' => $attached,
            'subnets' => array_map(function ($subnet) {
                return [
                    'type' => $subnet['type'] ?? 'cloud',
                    'ip_range' => $subnet['ip_range'] ?? '',
                    'network_zone' => $subnet['network_zone'] ?? '',
                    'gateway' => $subnet['gateway'] ?? '',
                ];
            }, (array) ($network['subnets'] ?? [])),
            'routes' => array_map(function ($route) {
                return [
                    'destination' => $route['destination'] ?? '',
                    'gateway' => $route['gateway'] ?? '',
                ];
            }, (array) ($network['routes'] ?? [])),
        ];
    }

    hetznercloud_SyncResources($params['serviceid'] ?? 0, 'network', array_map(function ($n) {
        return ['id' => $n['id'], 'name' => $n['name']];
    }, $networks));

    return hetznercloud_Ok('', $networks);
}

function hetznercloud_CreateNetwork($params, $name, $ipRange = '10.0.0.0/16')
{
    $options = hetznercloud_Options($params);

    if ($options['network_limit'] <= 0) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $existing = hetznercloud_ListNetworks($params);
    if ($existing['success'] && count($existing['data']) >= $options['network_limit']) {
        return hetznercloud_Fail(hetznercloud_L('limit_reached', ['limit' => $options['network_limit']]));
    }

    if (!preg_match('#^10\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2}$#', $ipRange)
        && !preg_match('#^172\.(1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3}/\d{1,2}$#', $ipRange)
        && !preg_match('#^192\.168\.\d{1,3}\.\d{1,3}/\d{1,2}$#', $ipRange)) {
        return hetznercloud_Fail('IP range must be inside 10.0.0.0/8, 172.16.0.0/12 or 192.168.0.0/16.');
    }

    $response = hetznercloud_Request($params, 'POST', 'networks', [
        'name' => hetznercloud_SafeName($name, 'net-' . ($params['serviceid'] ?? 0)),
        'ip_range' => $ipRange,
        'labels' => hetznercloud_Labels($params),
    ]);

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    $network = $response['data']['network'] ?? [];
    if (!empty($network['id'])) {
        hetznercloud_TrackResource($params['serviceid'] ?? 0, 'network', $network['id'], $network['name'] ?? '');
    }

    return hetznercloud_Ok(hetznercloud_L('success'), $network);
}

function hetznercloud_DeleteNetwork($params, $networkId)
{
    if (!hetznercloud_OwnsResource($params, 'networks', $networkId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $response = hetznercloud_Request($params, 'DELETE', "networks/{$networkId}");

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    hetznercloud_UntrackResource('network', $networkId);

    return hetznercloud_Ok(hetznercloud_L('success'));
}

function hetznercloud_NetworkSubnet($params, $networkId, $add, $data = [])
{
    if (!hetznercloud_OwnsResource($params, 'networks', $networkId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    if ($add) {
        $zone = $data['network_zone'] ?? '';
        if (!$zone) {
            $options = hetznercloud_Options($params);
            $zone = hetznercloud_NetworkZoneForLocation($params, $options['location']);
        }

        $body = [
            'type' => 'cloud',
            'network_zone' => $zone,
            'ip_range' => $data['ip_range'] ?? '',
        ];

        if ($body['ip_range'] === '') {
            unset($body['ip_range']);
        }

        $response = hetznercloud_Request($params, 'POST', "networks/{$networkId}/actions/add_subnet", $body);
    } else {
        $response = hetznercloud_Request($params, 'POST', "networks/{$networkId}/actions/delete_subnet", [
            'ip_range' => $data['ip_range'] ?? '',
        ]);
    }

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

function hetznercloud_NetworkRoute($params, $networkId, $add, $destination, $gateway)
{
    if (!hetznercloud_OwnsResource($params, 'networks', $networkId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $action = $add ? 'add_route' : 'delete_route';

    $response = hetznercloud_Request($params, 'POST', "networks/{$networkId}/actions/{$action}", [
        'destination' => $destination,
        'gateway' => $gateway,
    ]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

function hetznercloud_NetworkAttach($params, $networkId, $attach = true)
{
    if (!hetznercloud_OwnsResource($params, 'networks', $networkId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $serverId = hetznercloud_ServerId($params);

    if (!$serverId) {
        return hetznercloud_Fail(hetznercloud_L('server_missing'));
    }

    $action = $attach ? 'attach_to_network' : 'detach_from_network';

    $response = hetznercloud_Action($params, $serverId, $action, ['network' => (int) $networkId]);

    return $response['success']
        ? hetznercloud_Ok(hetznercloud_L('success'))
        : hetznercloud_Fail($response['message']);
}

/**
 * Network zone that matches a location (eu-central, us-east, ...).
 */
function hetznercloud_NetworkZoneForLocation($params, $locationName)
{
    foreach (hetznercloud_Locations($params) as $location) {
        if ($location['name'] === $locationName && $location['network_zone']) {
            return $location['network_zone'];
        }
    }

    return 'eu-central';
}

/* =========================================================================
 * Volumes
 * ====================================================================== */

function hetznercloud_ListVolumes($params)
{
    $result = hetznercloud_Collection($params, 'volumes', 'volumes', [
        'label_selector' => hetznercloud_LabelSelector($params['serviceid'] ?? 0),
    ]);

    if (!$result['success']) {
        return hetznercloud_Fail($result['message']);
    }

    $volumes = [];
    foreach ($result['items'] as $volume) {
        $volumes[] = [
            'id' => $volume['id'],
            'name' => $volume['name'],
            'size' => $volume['size'],
            'format' => $volume['format'] ?? '',
            'linux_device' => $volume['linux_device'] ?? '',
            'server' => $volume['server'] ?? null,
            'location' => $volume['location']['name'] ?? '',
        ];
    }

    hetznercloud_SyncResources($params['serviceid'] ?? 0, 'volume', array_map(function ($v) {
        return ['id' => $v['id'], 'name' => $v['name']];
    }, $volumes));

    return hetznercloud_Ok('', $volumes);
}

function hetznercloud_CreateVolume($params, $size, $format = 'ext4', $automount = false)
{
    return (new \LastWall\HetznerCloud\Resources\Volumes(hetznercloud_Client($params), (array) $params))
        ->create((int) $size, (string) $format, (bool) $automount)->toArray();
}

/* =========================================================================
 * SSH keys
 * ====================================================================== */

function hetznercloud_ListSshKeys($params)
{
    $result = hetznercloud_Collection($params, 'ssh_keys', 'ssh_keys', [
        'label_selector' => hetznercloud_LabelSelector($params['serviceid'] ?? 0),
    ]);

    if (!$result['success']) {
        return hetznercloud_Fail($result['message']);
    }

    $keys = [];
    foreach ($result['items'] as $key) {
        $keys[] = [
            'id' => $key['id'],
            'name' => $key['name'],
            'fingerprint' => $key['fingerprint'],
            'public_key' => $key['public_key'],
            'created' => $key['created'] ?? '',
        ];
    }

    hetznercloud_SyncResources($params['serviceid'] ?? 0, 'ssh_key', array_map(function ($k) {
        return ['id' => $k['id'], 'name' => $k['name']];
    }, $keys));

    return hetznercloud_Ok('', $keys);
}

function hetznercloud_CreateSshKey($params, $name, $publicKey)
{
    return (new \LastWall\HetznerCloud\Resources\SshKeys(hetznercloud_Client($params), (array) $params))
        ->create((string) $name, (string) $publicKey)->toArray();
}

function hetznercloud_DeleteSshKey($params, $keyId)
{
    if (!hetznercloud_OwnsResource($params, 'ssh_keys', $keyId)) {
        return hetznercloud_Fail(hetznercloud_L('feature_disabled'));
    }

    $response = hetznercloud_Request($params, 'DELETE', "ssh_keys/{$keyId}");

    if (!$response['success']) {
        return hetznercloud_Fail($response['message']);
    }

    hetznercloud_UntrackResource('ssh_key', $keyId);

    return hetznercloud_Ok(hetznercloud_L('success'));
}

/* =========================================================================
 * Purchasable add-ons
 * ====================================================================== */

/**
 * The product's configurable options, with prices and what the client holds
 * today. Buying more goes through the normal WHMCS upgrade flow so it is
 * invoiced properly; ChangePackage then reconciles the server.
 */
function hetznercloud_Addons($params)
{
    $productId = (int) ($params['pid'] ?? 0);
    $currencyId = (int) ($params['clientsdetails']['currency'] ?? 0);

    if (!$productId) {
        return hetznercloud_Ok('', ['items' => [], 'currency' => '']);
    }

    try {
        if (!$currencyId) {
            $currencyId = (int) Capsule::table('tblcurrencies')->where('default', 1)->value('id') ?: 1;
        }

        $currency = Capsule::table('tblcurrencies')->where('id', $currencyId)->first(['prefix', 'suffix', 'code']);

        $groupIds = Capsule::table('tblproductconfiglinks')->where('pid', $productId)->pluck('gid')->all();

        if (!$groupIds) {
            return hetznercloud_Ok('', ['items' => [], 'currency' => $currency->code ?? '']);
        }

        $rows = Capsule::table('tblproductconfigoptions')
            ->whereIn('gid', $groupIds)
            ->orderBy('order')
            ->get(['id', 'optionname', 'optiontype', 'qtyminimum', 'qtymaximum', 'hidden']);

        $selected = $params['configoptions'] ?? [];
        $items = [];

        foreach ($rows as $row) {
            if (!empty($row->hidden)) {
                continue;
            }

            $subs = Capsule::table('tblproductconfigoptionssub')
                ->where('configid', $row->id)
                ->orderBy('sortorder')
                ->get(['id', 'optionname']);

            $choices = [];
            foreach ($subs as $sub) {
                $price = Capsule::table('tblpricing')
                    ->where('type', 'configoptions')
                    ->where('currency', $currencyId)
                    ->where('relid', $sub->id)
                    ->value('monthly');

                $parts = explode('|', $sub->optionname, 2);

                $choices[] = [
                    'value' => trim($parts[0]),
                    'label' => trim($parts[1] ?? $parts[0]),
                    'monthly' => round((float) $price, 2),
                ];
            }

            $current = $selected[$row->optionname] ?? '';

            $items[] = [
                'name' => $row->optionname,
                'quantity' => (int) $row->optiontype === 4,
                'yesno' => (int) $row->optiontype === 3,
                'min' => (int) $row->qtyminimum,
                'max' => (int) $row->qtymaximum,
                'current' => is_scalar($current) ? (string) $current : '',
                'choices' => $choices,
            ];
        }

        return hetznercloud_Ok('', [
            'items' => $items,
            'currency' => $currency->code ?? '',
            'prefix' => $currency->prefix ?? '',
            'suffix' => $currency->suffix ?? '',
        ]);
    } catch (\Exception $e) {
        hetznercloud_LogCall('Addons', $productId, $e->getMessage());

        return hetznercloud_Fail(hetznercloud_L('request_failed'));
    }
}

/* =========================================================================
 * Shared guards
 * ====================================================================== */

/**
 * Confirm a resource carries this service's label before mutating it.
 *
 * The DB cache answers instantly for anything we created; otherwise we ask
 * Hetzner, because the label is the real source of truth.
 */
function hetznercloud_OwnsResource($params, $collection, $resourceId)
{
    return hetznercloud_Owned($params)->owns((string) $collection, $resourceId);
}

/**
 * Hetzner names must be RFC1123-ish.
 */
function hetznercloud_SafeName($name, $fallback)
{
    return \LastWall\HetznerCloud\Resources\Volumes::safeName((string) $name, (string) $fallback);
}
