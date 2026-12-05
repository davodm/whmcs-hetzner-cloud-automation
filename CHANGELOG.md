# Changelog

## Unreleased (fork)

### Fixed
- Client area read the removed `datacenter` field; now uses `location`. Dead `Datacenters()` call removed.
- Floating/Primary IP delete: unassign, wait for the action, then delete (`must_be_unassigned`).
- Terminate no longer reports success when billable extras remain; service is kept and a retry is queued.
- Pricing uses net prices, per selected location, converted with WHMCS currency rates.
- Plans are hidden in locations where Hetzner marks them unavailable or deprecated.
- API client: `429` + `Retry-After`, bounded retries, 5xx retry for GET only, `error.code` parsing, action polling.
- `ReconcileAddons` handles `both` floating protocol and downgrades.
- `ChangePackage` refuses irreversible disk downgrades and unavailable types, always restores power state.
- Suspended services cannot power on from the client area.
- Server token is stored plain in `tblservers.accesshash` (WHMCS hands it to modules undecrypted); legacy encrypted rows still work.
- Out-of-stock create fails with a clear message, writes an Activity Log entry, and never switches location.
- Removed `curl_close()` (deprecated in PHP 8.5).

### Added
- Namespaced `src/` architecture (`Api`, `Catalog`, `Provision`, `Resources`, `Queue`, `Sync`, `Whmcs`) behind the existing `hetznercloud_*` functions.
- `src/Features` (`Images`, `Firewalls`, `Networks`, `ServerOps`, `Metrics`) and extended `Resources`: former procedural handlers in `functions.php` are now one-line delegates; signatures and return shapes unchanged. Tests cover ownership refusal, happy path and API errors.
- Job queue (`mod_hetznercloud_jobs`), cron worker, async create/terminate, daily reconcile, admin queue view.
- `PriceSync` and `CatalogSync` with dry-run and manual addon buttons.
- IPv6-only products, Primary IP management, floating IP sync.
- PHPUnit suite, PHPStan level 8, GitHub Actions CI (PHP 8.2/8.3/8.4/8.5), Docker WHMCS 9.0.9 stack, live smoke script.

- Addon settings `vat_pct` (unreclaimable Hetzner VAT added to cost) and `eur_rate` (fallback rate when WHMCS has no EUR currency).

### Changed
- PHP floor is 8.2.
- Dev tooling accepts PHPUnit 11-13 and `illuminate/database` 12-13; `composer.lock` is no longer committed so CI resolves per PHP version (the old lock required PHP 8.4 and broke 8.2/8.3).
- Added `.env.example` for the live smoke test.
