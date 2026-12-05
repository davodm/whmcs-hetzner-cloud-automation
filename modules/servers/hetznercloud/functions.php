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
 * All product/configurable settings for a service in one array.
 */
function hetznercloud_Options($params)
{
    return \LastWall\HetznerCloud\Whmcs\ConfigOptions::resolve((array) $params);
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
    return \LastWall\HetznerCloud\Features\Metrics::formatBytes($bytes, (int) $decimals);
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
 * Feature module of the given class (Images, Firewalls, ...) for one service.
 */
function hetznercloud_Feature($class, $params)
{
    $class = '\\LastWall\\HetznerCloud\\Features\\' . $class;

    return new $class(hetznercloud_Client($params), (array) $params);
}

/* =========================================================================
 * Server operations (power, rebuild, rescue, rdns, console)
 * ====================================================================== */

/**
 * poweron | poweroff | shutdown | reboot | reset
 */
function hetznercloud_PowerAction($params, $action)
{
    return hetznercloud_Feature('ServerOps', $params)->power((string) $action)->toArray();
}

/**
 * Reset the root password and store it back on the WHMCS service.
 */
function hetznercloud_ResetRootPassword($params)
{
    return hetznercloud_Feature('ServerOps', $params)->resetRootPassword()->toArray();
}

/**
 * Rebuild from an image (or a snapshot id).
 */
function hetznercloud_Rebuild($params, $image)
{
    return hetznercloud_Feature('ServerOps', $params)->rebuild((string) $image)->toArray();
}

function hetznercloud_Rescue($params, $enable, $type = 'linux64')
{
    return hetznercloud_Feature('ServerOps', $params)->rescue((bool) $enable, (string) $type)->toArray();
}

function hetznercloud_SetServerRdns($params, $ip, $hostname)
{
    return hetznercloud_Feature('ServerOps', $params)->setRdns((string) $ip, (string) $hostname)->toArray();
}

/**
 * Request a noVNC session and return the local console URL.
 */
function hetznercloud_Console($params)
{
    return hetznercloud_Feature('ServerOps', $params)->console()->toArray();
}

/* =========================================================================
 * Task history, metrics & bandwidth
 * ====================================================================== */

function hetznercloud_History($params, $limit = 40)
{
    return hetznercloud_Feature('Metrics', $params)->history((int) $limit)->toArray();
}

/**
 * @param int $minutes Window length in minutes (30 minutes to 30 days)
 */
function hetznercloud_Metrics($params, $minutes = 1440)
{
    return hetznercloud_Feature('Metrics', $params)->charts((int) $minutes)->toArray();
}

function hetznercloud_Bandwidth($params)
{
    return hetznercloud_Feature('Metrics', $params)->bandwidth()->toArray();
}

/* =========================================================================
 * Images: backups, snapshots & ISO
 * ====================================================================== */

/**
 * @param string $type snapshot|backup
 */
function hetznercloud_ListImages($params, $type)
{
    return hetznercloud_Feature('Images', $params)->list((string) $type)->toArray();
}

function hetznercloud_CreateSnapshot($params, $description = '')
{
    return hetznercloud_Feature('Images', $params)->createSnapshot((string) $description)->toArray();
}

function hetznercloud_DeleteImage($params, $imageId)
{
    return hetznercloud_Feature('Images', $params)->delete($imageId)->toArray();
}

function hetznercloud_RestoreImage($params, $imageId)
{
    return hetznercloud_Feature('Images', $params)->restore($imageId)->toArray();
}

function hetznercloud_Backups($params, $enable)
{
    return hetznercloud_Feature('Images', $params)->backups((bool) $enable)->toArray();
}

function hetznercloud_AttachIso($params, $iso)
{
    return hetznercloud_Feature('Images', $params)->attachIso((string) $iso)->toArray();
}

function hetznercloud_DetachIso($params)
{
    return hetznercloud_Feature('Images', $params)->detachIso()->toArray();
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
    return hetznercloud_FloatingIps($params)->order((string) $type)->toArray();
}

function hetznercloud_DeleteFloatingIp($params, $ipId)
{
    return hetznercloud_FloatingIps($params)->delete($ipId)->toArray();
}

function hetznercloud_AssignFloatingIp($params, $ipId, $assign = true)
{
    return hetznercloud_FloatingIps($params)->assign($ipId, (bool) $assign)->toArray();
}

function hetznercloud_FloatingIpRdns($params, $ipId, $ip, $hostname)
{
    return hetznercloud_FloatingIps($params)->setDnsPtr($ipId, (string) $ip, (string) $hostname)->toArray();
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
    return hetznercloud_Feature('Firewalls', $params)->list()->toArray();
}

function hetznercloud_CreateFirewall($params, $name, $applyToServer = true)
{
    return hetznercloud_Feature('Firewalls', $params)->create((string) $name, (bool) $applyToServer)->toArray();
}

/**
 * Replace the rule set of a firewall, enforcing the per-direction limits.
 *
 * @param array $rules [{direction, protocol, port, source_ips[], destination_ips[], description}]
 */
function hetznercloud_SetFirewallRules($params, $firewallId, array $rules)
{
    return hetznercloud_Feature('Firewalls', $params)->setRules($firewallId, $rules)->toArray();
}

function hetznercloud_ApplyFirewall($params, $firewallId, $apply = true)
{
    return hetznercloud_Feature('Firewalls', $params)->apply($firewallId, (bool) $apply)->toArray();
}

function hetznercloud_DeleteFirewall($params, $firewallId)
{
    return hetznercloud_Feature('Firewalls', $params)->delete($firewallId)->toArray();
}

/* =========================================================================
 * Private networks
 * ====================================================================== */

function hetznercloud_ListNetworks($params)
{
    return hetznercloud_Feature('Networks', $params)->list()->toArray();
}

function hetznercloud_CreateNetwork($params, $name, $ipRange = '10.0.0.0/16')
{
    return hetznercloud_Feature('Networks', $params)->create((string) $name, (string) $ipRange)->toArray();
}

function hetznercloud_DeleteNetwork($params, $networkId)
{
    return hetznercloud_Feature('Networks', $params)->delete($networkId)->toArray();
}

function hetznercloud_NetworkSubnet($params, $networkId, $add, $data = [])
{
    return hetznercloud_Feature('Networks', $params)->subnet($networkId, (bool) $add, (array) $data)->toArray();
}

function hetznercloud_NetworkRoute($params, $networkId, $add, $destination, $gateway)
{
    return hetznercloud_Feature('Networks', $params)->route($networkId, (bool) $add, (string) $destination, (string) $gateway)->toArray();
}

function hetznercloud_NetworkAttach($params, $networkId, $attach = true)
{
    return hetznercloud_Feature('Networks', $params)->attach($networkId, (bool) $attach)->toArray();
}

/**
 * Network zone that matches a location (eu-central, us-east, ...).
 */
function hetznercloud_NetworkZoneForLocation($params, $locationName)
{
    return hetznercloud_Feature('Networks', $params)->zoneForLocation((string) $locationName);
}

/* =========================================================================
 * Volumes
 * ====================================================================== */

function hetznercloud_ListVolumes($params)
{
    return (new \LastWall\HetznerCloud\Resources\Volumes(hetznercloud_Client($params), (array) $params))->list()->toArray();
}

/* =========================================================================
 * SSH keys
 * ====================================================================== */

function hetznercloud_ListSshKeys($params)
{
    return (new \LastWall\HetznerCloud\Resources\SshKeys(hetznercloud_Client($params), (array) $params))->list()->toArray();
}

function hetznercloud_CreateSshKey($params, $name, $publicKey)
{
    return (new \LastWall\HetznerCloud\Resources\SshKeys(hetznercloud_Client($params), (array) $params))
        ->create((string) $name, (string) $publicKey)->toArray();
}

function hetznercloud_DeleteSshKey($params, $keyId)
{
    return (new \LastWall\HetznerCloud\Resources\SshKeys(hetznercloud_Client($params), (array) $params))->delete($keyId)->toArray();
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
