# Architecture

WHMCS entry points (`hetznercloud.php`, `clientarea.php`, `admin.php`, `hooks.php`) are thin `hetznercloud_*` functions (one-line delegates in `functions.php`, signatures and `['success','message','data']` shapes unchanged) that delegate to classes in `modules/servers/hetznercloud/src/` (namespace `LastWall\HetznerCloud`, loaded by `src/autoload.php`, no Composer at runtime).

| Module | Role |
|---|---|
| `Api\Client` | HTTP, auth, retry (429 always, 5xx/connection for GET only), error mapping, pagination, `waitAction`. Transport and sleep are injectable. |
| `Catalog\Catalog`, `Catalog\Cache` | Server types, locations, images, per-location net pricing and availability; DB-backed cache (`mod_hetznercloud_cache`). |
| `Provision\Provisioner` | create, suspend, unsuspend, changePlan, terminate. |
| `Provision\Reconciler` | Daily WHMCS vs Hetzner comparison; floating IP sync. |
| `Features\Feature` | Base of the per-service feature modules: `Client` + WHMCS `$params`, ownership (`Owned`), uniform `Result` handling. |
| `Features\Images`, `Firewalls`, `Networks` | Snapshots/backups/ISO, firewall rules, private networks. |
| `Features\ServerOps`, `Metrics` | Power, rebuild, rescue, rDNS, root password, console; task history, charts, bandwidth. |
| `Resources\*` | `Tracker` (labels + `mod_hetznercloud_resources` cache), `Owned` (ownership check, ordered cleanup), `FloatingIps`, `PrimaryIps`, `Volumes`, `SshKeys`. |
| `Queue\Queue`, `Queue\Worker` | Job table, locking, backoff, terminal alert. |
| `Sync\PriceSync`, `Sync\CatalogSync` | Pricing and catalog refresh with dry-run. |
| `Whmcs\*` | `Services`, `ConfigOptions`, `Settings`: the only code touching Capsule/tblhosting. |
| `Support\Env`, `Support\Result` | Module log/lang bridge; result value object. |

## Ownership

Every resource is labelled `whmcs=true`, `whmcs_service=<id>`. Labels at Hetzner are the source of truth; `mod_hetznercloud_resources` is only a cache. Mutations check ownership first.

## Job lifecycle

`mod_hetznercloud_jobs`: `pending -> (claim, locked_until) -> done | pending (backoff 30s*2^n, max 1h) | failed (after max_attempts, default 6)`.

- `AfterCronJob` runs `Worker::run()`.
- `finish_create`: wait for the create action, then backups, volume, floating IPs.
- `terminate`: retry of the verified cleanup after a failed `TerminateAccount`.
- Terminal failure writes to the Activity Log and Module Log.

## Failure policy

No automatic location fallback: the customer bought a specific location. A failed create (including `resource_unavailable`) returns `Error: ...` to WHMCS, logs to the Activity Log, and leaves the service Pending for the admin to retry, relocate or refund. Auto-refund is deliberately not done by the module.

## Currency

Hetzner prices are net EUR. `hetznercloud_ConvertEur()` converts into every `tblcurrencies` row using the EUR row's rate; without one, addon setting `eur_rate` is used, else 1:1 (the addon warns). Addon setting `vat_pct` multiplies the net cost first; `PriceSync` ratios are unaffected by it. Prices are written once; `PriceSync` rescales by ratio afterwards, so markup survives.

## Terminate order

Unassign floating IPs and wait, detach volumes/firewalls/networks, delete labelled extras, list again to verify none remain, delete the server. Any leftover returns an error so WHMCS keeps the service.

## Testing

`tests/` runs without WHMCS: Capsule is aliased to illuminate/database on in-memory SQLite, HTTP goes through `FakeHetzner`. `tests/smoke/live.php` exercises the real API with label-scoped teardown.
