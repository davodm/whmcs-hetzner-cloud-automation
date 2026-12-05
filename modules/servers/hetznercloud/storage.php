<?php
/**
 * Local persistence for the Hetzner Cloud module.
 *
 * Hetzner labels are the source of truth for which resource belongs to which
 * WHMCS service; the mod_hetznercloud_resources table is a cache so listings
 * and limit checks do not need an API round trip.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/api.php';

/* -------------------------------------------------------------------------
 * Security helpers
 *
 * Shared by the client area, the admin service page and the addon, so all
 * three use one CSRF token and one crypto path.
 * ---------------------------------------------------------------------- */

/**
 * Session CSRF token.
 *
 * Prefers WHMCS's own token so it matches anything the host renders, and falls
 * back to a token of our own if that helper is ever removed.
 */
function hetznercloud_CsrfToken()
{
    if (function_exists('generate_token')) {
        $token = generate_token('plain');

        if (is_string($token) && $token !== '') {
            return $token;
        }
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if (empty($_SESSION['hetznercloud_token'])) {
        $_SESSION['hetznercloud_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['hetznercloud_token'];
}

/**
 * Constant-time CSRF check for a submitted form or JSON call.
 */
function hetznercloud_CheckCsrf($submitted)
{
    $expected = hetznercloud_CsrfToken();

    return is_string($submitted) && $submitted !== '' && hash_equals($expected, $submitted);
}

/**
 * The logged-in admin id, or 0.
 *
 * Uses the WHMCS 8/9 CurrentUser service when available and falls back to the
 * session key older releases populate.
 */
function hetznercloud_CurrentAdminId()
{
    if (class_exists('\WHMCS\Authentication\CurrentUser')) {
        try {
            $admin = (new \WHMCS\Authentication\CurrentUser())->admin();

            if ($admin && !empty($admin->id)) {
                return (int) $admin->id;
            }
        } catch (\Throwable $e) {
            // fall through to the session
        }
    }

    return (int) ($_SESSION['adminid'] ?? 0);
}

/**
 * The logged-in client id, or 0.
 */
function hetznercloud_CurrentClientId()
{
    if (class_exists('\WHMCS\Authentication\CurrentUser')) {
        try {
            $client = (new \WHMCS\Authentication\CurrentUser())->client();

            if ($client && !empty($client->id)) {
                return (int) $client->id;
            }
        } catch (\Throwable $e) {
            // fall through to the session
        }
    }

    return (int) ($_SESSION['uid'] ?? 0);
}

/**
 * Encrypt a secret with WHMCS's key.
 *
 * Returns null when the helper is unavailable, so a caller stores nothing
 * rather than silently writing a plaintext password to the database.
 */
function hetznercloud_Encrypt($value)
{
    if (!function_exists('encrypt')) {
        hetznercloud_LogCall('Encrypt', '', 'WHMCS encrypt() is unavailable - secret not stored');
        return null;
    }

    return encrypt($value);
}

/**
 * Decrypt a WHMCS-encrypted value.
 */
function hetznercloud_Decrypt($value)
{
    if ($value === null || $value === '' || !function_exists('decrypt')) {
        return '';
    }

    return (string) decrypt($value);
}

/* -------------------------------------------------------------------------
 * Schema
 * ---------------------------------------------------------------------- */

/**
 * Create the module tables. Safe to call repeatedly.
 */
function hetznercloud_InstallTables()
{
    static $done = null;

    if ($done !== null) {
        return $done;
    }

    try {
        if (!Capsule::schema()->hasTable('mod_hetznercloud_resources')) {
            Capsule::schema()->create('mod_hetznercloud_resources', function ($table) {
                $table->increments('id');
                $table->integer('serviceid')->index();
                $table->string('type', 32)->index();
                $table->string('resource_id', 64);
                $table->string('name', 191)->default('');
                $table->text('meta')->nullable();
                $table->integer('created_at')->default(0);
                $table->integer('updated_at')->default(0);
                $table->unique(['type', 'resource_id'], 'hc_type_resource');
            });
        }

        if (!Capsule::schema()->hasTable('mod_hetznercloud_settings')) {
            Capsule::schema()->create('mod_hetznercloud_settings', function ($table) {
                $table->string('setting', 64)->primary();
                $table->text('value')->nullable();
            });
        }

        if (!Capsule::schema()->hasTable('mod_hetznercloud_cache')) {
            Capsule::schema()->create('mod_hetznercloud_cache', function ($table) {
                $table->string('cache_key', 64)->primary();
                $table->longText('value');
                $table->integer('updated_at')->default(0);
            });
        }

        \LastWall\HetznerCloud\Queue\Queue::install();
        \LastWall\HetznerCloud\Sync\PriceSync::install();

        $done = true;
    } catch (\Exception $e) {
        hetznercloud_LogCall('InstallTables', '', $e->getMessage());
        $done = false;
    }

    return $done;
}

/* -------------------------------------------------------------------------
 * Settings (global + per product)
 * ---------------------------------------------------------------------- */

/**
 * Read a module setting.
 */
function hetznercloud_Setting($key, $default = null, $forget = false)
{
    if ($forget) {
        \LastWall\HetznerCloud\Whmcs\Settings::forget();
        return $default;
    }

    return \LastWall\HetznerCloud\Whmcs\Settings::get((string) $key, $default);
}

/**
 * Write a module setting.
 */
function hetznercloud_SetSetting($key, $value)
{
    return \LastWall\HetznerCloud\Whmcs\Settings::set((string) $key, $value);
}

/* -------------------------------------------------------------------------
 * Per-product feature matrix
 *
 * WHMCS only gives a module 24 configoption slots, which is not enough to hold
 * a switch per feature. Feature visibility therefore lives here and is edited
 * from Addons > Hetzner Cloud. Anything not saved falls back to the default
 * below, so a product an admin never touched still gets the full panel.
 * ---------------------------------------------------------------------- */

/**
 * Every switchable client-area feature.
 *
 * "billable" marks the ones that cost the customer money, so they default to
 * off and are sold through a configurable option instead.
 */
function hetznercloud_FeatureDefinitions()
{
    return \LastWall\HetznerCloud\Whmcs\Settings::featureDefinitions();
}

/**
 * Numeric per-product limits. A null value means "inherit the product setting".
 */
function hetznercloud_LimitDefinitions()
{
    return \LastWall\HetznerCloud\Whmcs\Settings::limitDefinitions();
}

/**
 * Saved overrides for a product.
 *
 * @return array{features:array<string,bool>,limits:array<string,int|null>}
 */
function hetznercloud_ProductOverrides($productId)
{
    return \LastWall\HetznerCloud\Whmcs\Settings::productOverrides((int) $productId);
}

/**
 * Store the overrides for a product.
 */
function hetznercloud_SaveProductOverrides($productId, array $features, array $limits)
{
    return \LastWall\HetznerCloud\Whmcs\Settings::saveProductOverrides((int) $productId, $features, $limits);
}

/* -------------------------------------------------------------------------
 * Labels
 * ---------------------------------------------------------------------- */

/**
 * Labels stamped onto every Hetzner resource this module creates.
 */
function hetznercloud_Labels($params)
{
    return \LastWall\HetznerCloud\Resources\Tracker::labels($params);
}

/**
 * Label selector string used to query resources belonging to a service.
 */
function hetznercloud_LabelSelector($serviceId)
{
    return \LastWall\HetznerCloud\Resources\Tracker::selector((int) $serviceId);
}

/* -------------------------------------------------------------------------
 * Resource cache
 * ---------------------------------------------------------------------- */

/**
 * Remember a Hetzner resource against a WHMCS service.
 */
function hetznercloud_TrackResource($serviceId, $type, $resourceId, $name = '', $meta = [])
{
    return \LastWall\HetznerCloud\Resources\Tracker::track((int) $serviceId, (string) $type, $resourceId, (string) $name, (array) $meta);
}

/**
 * Forget a resource (after it has been deleted at Hetzner).
 */
function hetznercloud_UntrackResource($type, $resourceId)
{
    return \LastWall\HetznerCloud\Resources\Tracker::untrack((string) $type, $resourceId);
}

/**
 * Forget every resource of a service (used on termination).
 */
function hetznercloud_UntrackService($serviceId)
{
    return \LastWall\HetznerCloud\Resources\Tracker::untrackService((int) $serviceId);
}

/**
 * Cached resources for a service.
 *
 * @return array[] each entry: id, type, resource_id, name, meta
 */
function hetznercloud_TrackedResources($serviceId, $type = null)
{
    return \LastWall\HetznerCloud\Resources\Tracker::tracked((int) $serviceId, $type === null ? null : (string) $type);
}

/**
 * Which service owns a given resource (used to authorise client actions).
 */
function hetznercloud_ResourceOwner($type, $resourceId)
{
    return \LastWall\HetznerCloud\Resources\Tracker::owner((string) $type, $resourceId);
}

/**
 * Replace the cached set for one resource type with what the API just returned.
 *
 * @param array $items Hetzner objects (must contain id / name)
 */
function hetznercloud_SyncResources($serviceId, $type, array $items)
{
    return \LastWall\HetznerCloud\Resources\Tracker::sync((int) $serviceId, (string) $type, $items);
}
