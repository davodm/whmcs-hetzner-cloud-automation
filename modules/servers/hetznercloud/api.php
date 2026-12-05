<?php
/**
 * Hetzner Cloud API client for WHMCS.
 *
 * Thin, generic REST wrapper. Everything below this file talks to Hetzner
 * through hetznercloud_Request() / hetznercloud_Action() only.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/storage.php';

if (!defined('HETZNERCLOUD_MAX_RETRIES')) {
    define('HETZNERCLOUD_MAX_RETRIES', 3);
}

if (!defined('HETZNERCLOUD_API_BASE')) {
    define('HETZNERCLOUD_API_BASE', 'https://api.hetzner.cloud/v1');
}

/* -------------------------------------------------------------------------
 * Credentials
 * ---------------------------------------------------------------------- */

/**
 * Resolve the Hetzner API token.
 *
 * WHMCS hands serveraccesshash to module functions exactly as stored (plain text;
 * only the server password column is encrypted). Outside of that flow (addon page, cron, console) we fall back to the first
 * enabled hetznercloud server entry.
 */
function hetznercloud_Token($params = [])
{
    if (!empty($params['serveraccesshash'])) {
        return hetznercloud_UnlockToken($params['serveraccesshash']);
    }

    static $fallback = null;

    if ($fallback === null) {
        $fallback = '';

        foreach (hetznercloud_ServerEntries() as $server) {
            $token = hetznercloud_UnlockToken($server->accesshash);
            if ($token !== '') {
                $fallback = $token;
                break;
            }
        }
    }

    return $fallback;
}

/**
 * Every WHMCS server entry using this module, active ones first.
 */
function hetznercloud_ServerEntries()
{
    try {
        return Capsule::table('tblservers')
            ->where('type', 'hetznercloud')
            ->where('disabled', 0)
            ->orderBy('active', 'desc')
            ->orderBy('id')
            ->get(['id', 'name', 'accesshash', 'active']);
    } catch (\Exception $e) {
        return [];
    }
}

/**
 * Turn a stored access hash into a usable token.
 *
 * WHMCS stores it as plain text, but rows saved by earlier module versions are
 * encrypted, and decrypt() hands back junk for plain text. A Hetzner token
 * is 64 alphanumeric characters, which makes the two cases easy to tell apart.
 */
function hetznercloud_UnlockToken($accessHash)
{
    $raw = hetznercloud_CleanToken($accessHash);

    if ($raw === '') {
        return '';
    }

    if (hetznercloud_LooksLikeToken($raw)) {
        return $raw;
    }

    if (function_exists('hetznercloud_Decrypt')) {
        $decrypted = hetznercloud_CleanToken(hetznercloud_Decrypt($accessHash));

        if ($decrypted !== '') {
            return $decrypted;
        }
    }

    return $raw;
}

/**
 * Strip anything that cannot legally sit in an Authorization header.
 * A stray newline pasted with the token makes cURL emit a malformed request,
 * which comes back as an opaque HTTP 400.
 */
function hetznercloud_CleanToken($value)
{
    return trim(preg_replace('/[^\x21-\x7E]/', '', (string) $value));
}

/**
 * Hetzner Cloud API tokens are 64 alphanumeric characters.
 */
function hetznercloud_LooksLikeToken($value)
{
    return (bool) preg_match('/^[A-Za-z0-9]{40,128}$/', (string) $value);
}

/* -------------------------------------------------------------------------
 * Core request
 * ---------------------------------------------------------------------- */

/**
 * How long a single API call may take.
 *
 * Kept below PHP's own execution limit: a cURL timeout longer than
 * max_execution_time means a slow Hetzner response kills the whole page
 * instead of returning an error, which shows up as a blank product page.
 */
function hetznercloud_ApiTimeout()
{
    $configured = function_exists('hetznercloud_Setting')
        ? (int) hetznercloud_Setting('api_timeout', 20)
        : 20;

    $timeout = max(5, min(60, $configured ?: 20));
    $limit = (int) ini_get('max_execution_time');

    if ($limit > 0) {
        // Leave room for the rest of the page to render.
        $timeout = min($timeout, max(5, $limit - 5));
    }

    return $timeout;
}

/**
 * API client for a set of module params.
 */
function hetznercloud_Client($params = [])
{
    return new \LastWall\HetznerCloud\Api\Client(hetznercloud_Token($params), hetznercloud_ApiTimeout());
}

/**
 * Seconds to wait before retry number $attempt (0-based).
 */
function hetznercloud_RetryDelay($attempt, array $headers = [])
{
    return \LastWall\HetznerCloud\Api\Client::retryDelay((int) $attempt, $headers);
}

/**
 * Perform a request against the Hetzner Cloud API.
 *
 * @return array{success:bool,code:int,data:array,message:string,error_code?:string}
 *         error_code is Hetzner's machine-readable error.code on failures
 */
function hetznercloud_Request($params, $method, $path, $body = null, $query = [])
{
    return hetznercloud_Client($params)->request($method, $path, $body, $query);
}

/**
 * Turn a Hetzner error payload into a readable sentence.
 */
function hetznercloud_ErrorMessage($data, $code, $raw = '')
{
    return \LastWall\HetznerCloud\Api\Client::errorMessage((array) $data, (int) $code, (string) $raw);
}

/**
 * Write to the WHMCS module log (Utilities > Logs > Module Log).
 */
function hetznercloud_LogCall($action, $request, $response)
{
    \LastWall\HetznerCloud\Support\Env::log($action, $request, $response);
}

/**
 * GET a collection, following pagination.
 *
 * @param string $key Response key holding the collection, e.g. "servers"
 */
function hetznercloud_Collection($params, $path, $key, $query = [])
{
    return hetznercloud_Client($params)->collection($path, $key, $query);
}

/**
 * Fire a server action.
 */
function hetznercloud_Action($params, $serverId, $action, $body = [])
{
    if (!$serverId) {
        return ['success' => false, 'code' => 0, 'data' => [], 'message' => 'Server ID is missing.'];
    }

    return hetznercloud_Request($params, 'POST', "servers/{$serverId}/actions/{$action}", $body ?: new stdClass());
}

/**
 * Block until an action finishes (or the timeout expires).
 *
 * @return bool true when the action reported success
 */
function hetznercloud_WaitAction($params, $actionId, $timeout = 60)
{
    return hetznercloud_Client($params)->waitAction($actionId, (int) $timeout);
}

/* -------------------------------------------------------------------------
 * Cached reference data (server types, images, locations, ISOs, datacenters)
 * ---------------------------------------------------------------------- */

/**
 * Reference-data catalogue for a set of module params.
 */
function hetznercloud_Catalog($params = [])
{
    return new \LastWall\HetznerCloud\Catalog\Catalog(hetznercloud_Client($params));
}

/**
 * Drop every cached reference list.
 */
function hetznercloud_ClearCache()
{
    return \LastWall\HetznerCloud\Catalog\Cache::clear();
}

/**
 * @see \LastWall\HetznerCloud\Catalog\Catalog::typeAvailable()
 */
function hetznercloud_TypeAvailable($params, $type, $location)
{
    return hetznercloud_Catalog($params)->typeAvailable((string) $type, (string) $location);
}

/**
 * All server types, sorted by price (net EUR per month); see Catalog::serverTypes().
 */
function hetznercloud_ServerTypes($params = [], $location = null)
{
    return hetznercloud_Catalog($params)->serverTypes($location === null ? null : (string) $location);
}

function hetznercloud_Locations($params = [])
{
    return hetznercloud_Catalog($params)->locations();
}

function hetznercloud_Images($params = [])
{
    return hetznercloud_Catalog($params)->images();
}

function hetznercloud_Isos($params = [])
{
    return hetznercloud_Catalog($params)->isos();
}

/* -------------------------------------------------------------------------
 * Dropdown helpers
 *
 * Product settings, the configurable option generator and the product creator
 * all build their option strings here, so a value written by one is always
 * selectable in the others.
 * ---------------------------------------------------------------------- */

/**
 * Build a WHMCS dropdown option list ("value|Label", comma separated).
 * Commas are stripped from labels because WHMCS splits the list on them.
 */
function hetznercloud_DropdownOptions(array $pairs)
{
    $entries = [];

    foreach ($pairs as $value => $label) {
        $entries[] = hetznercloud_DropdownValue($value, $label);
    }

    return implode(',', $entries);
}

/**
 * A single "value|Label" entry.
 */
function hetznercloud_DropdownValue($value, $label)
{
    return $value . '|' . trim(str_replace(',', ' ', (string) $label));
}

/**
 * Server types as value => label.
 */
function hetznercloud_TypePairs($params = [])
{
    $pairs = [];

    foreach (hetznercloud_ServerTypes($params) as $type) {
        $pairs[$type['name']] = strtoupper($type['name']) . ' - ' . $type['cores'] . ' vCPU / '
            . $type['memory'] . ' GB RAM / ' . $type['disk'] . ' GB';
    }

    return $pairs;
}

/**
 * Locations as value => label.
 */
function hetznercloud_LocationPairs($params = [])
{
    $pairs = [];

    foreach (hetznercloud_Locations($params) as $location) {
        $pairs[$location['name']] = ($location['city'] ?: $location['description'])
            . ' ' . strtoupper($location['country']) . ' (' . $location['name'] . ')';
    }

    return $pairs;
}

/**
 * System images as value => label.
 */
function hetznercloud_ImagePairs($params = [])
{
    $pairs = [];

    foreach (hetznercloud_Images($params) as $image) {
        if ($image['type'] !== 'system') {
            continue;
        }
        $pairs[$image['name']] = $image['description'];
    }

    return $pairs;
}

/**
 * Hetzner price list (used for the floating IP surcharge display).
 */
function hetznercloud_Pricing($params = [])
{
    return hetznercloud_Catalog($params)->pricing();
}
