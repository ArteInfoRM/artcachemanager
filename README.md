# Art Cache Manager

> PrestaShop module — monitor and clear **OPcache** and **Memcached** directly from the back-office.
> **Designed for VPS and dedicated servers.** On shared hosting both caches are typically inaccessible or shared across all tenants — see the [Shared hosting considerations](#shared-hosting-considerations) section below.

![PrestaShop](https://img.shields.io/badge/PrestaShop-1.7.8%20%2F%208.x%20%2F%209.x-blue)
![PHP](https://img.shields.io/badge/PHP-7.4%20→%208.5-777bb4)
![License](https://img.shields.io/badge/license-AFL%203.0-green)
![Version](https://img.shields.io/badge/version-1.1.0-informational)

---

## Overview

Art Cache Manager by Tecnoacquisti.com® helps store operators manage PHP and application caches.

- **See** the real-time state of OPcache and Memcached without SSH access
- **Clear** each cache independently with a single click
- **Automate** cache clearing whenever PrestaShop flushes its own cache

## Checking an update

For shops that frequently upload modules from the back office, consider enabling `opcache.validate_timestamps=1` with `opcache.revalidate_freq=0` in the web PHP configuration. PHP then checks timestamps on each request. This adds filesystem work and cannot reload classes already declared in the current request. The module leaves PHP settings unchanged.

1. Back up files and the database. Use the native PrestaShop module manager to upgrade one module.
2. Open **Art Cache Manager** and choose **Check versions**. When available, the last detected target is preselected for the employee. A refresh request alone says nothing about migration success.
3. Compare the main file, loaded module and database versions. The panel also reads available default and back-office language XML metadata. A question mark indicates missing or unverifiable data, including dynamic version expressions and disabled modules with no runtime version.
4. If PHP still loads the old version, choose **Refresh OPcache for this module**. The browser requests another check after a successful refresh. With JavaScript disabled, click **Check versions** again.
5. If the database and files disagree, stop and inspect the package, upgrade scripts and logs. Verify completed migrations before retrying. Never force the database version to match the files. Matching labels cannot prove migration success.

The module uses the current PHP cache instance. CLI checks do not refresh PHP-FPM. Other nodes, removed files, overrides outside the module and preloaded classes may need separate deployment steps.

## Features

### OPcache panel

| Metric | Detail |
|---|---|
| Status | Enabled / disabled, PHP version |
| Memory | Used / free / wasted with colour-coded progress bar |
| Hit rate | Colour-coded progress bar (green ≥ 80 %, amber ≥ 50 %, red < 50 %) |
| Counters | Cached scripts, max cached keys, hits, misses |
| INI snapshot | `memory_consumption`, `max_accelerated_files`, `revalidate_freq` |
| Notices | `validate_timestamps = 0` warning, restart pending/in-progress banner |

### Memcached / Memcache panel

| Metric | Detail |
|---|---|
| Status | Active / inactive with reason (PS cache disabled, wrong adapter, …) |
| Adapter | `CacheMemcached` (PHP `memcached` ext) or `CacheMemcache` (PHP `memcache` ext) |
| Global stats | Hit rate bar, items, memory used, evictions |
| Per-server | Version, uptime, items, memory used / max, connections (multi-server setups) |

### Configuration

- **Selective refresh** is enabled on installation and added during upgrade. It targets the updated module only.
- **Full OPcache reset** and **Memcached flush** are separate options, off on new installs. Upgrading preserves existing choices. Leave both off when other sites share these caches.

## Compatibility

| Dimension | Range |
|---|---|
| PrestaShop | PrestaShop 1.7.8 / 8.x / 9.x |
| PHP | 7.4 → 8.5 |
| Memcached ext | `memcached` ≥ 3.x and legacy `memcache` |
| DB | MariaDB / MySQL (standard PS requirement) |

---

## Requirements

- PHP extension **`opcache`** (optional — OPcache panel is hidden if absent)
- PHP extension **`memcached`** or **`memcache`** (optional — Memcached panel requires it)
- PrestaShop external cache set to **Memcached** or **Memcache** in *Advanced Parameters → Performance* for the Memcached panel to be active

---

## Shared hosting considerations

A full OPcache reset affects all sites sharing the instance. Memcached flushes affect all clients using the same daemon. Confirm isolation with your host before enabling either operation.

Selective invalidation requires access to `opcache_invalidate`. Statistics depend on `opcache_get_status`. PHP settings such as `disable_functions` or `opcache.restrict_api` may limit them independently. A missing statistics panel does not necessarily prevent selective refresh.

## Installation

### From the back-office

1. Zip the `artcachemanager/` directory
2. Go to **Modules → Module Manager → Upload a module**
3. Upload the zip and click **Install**

### Via CLI (recommended for dev environments)

```bash
php bin/console prestashop:module install artcachemanager
```

---

## How cache state is read

PrestaShop stores the cache on/off switch and the active adapter in
`app/config/parameters.php` (keys `ps_cache_enable` and `ps_caching`).
This file is written by `PhpParameters::saveConfiguration()` when the operator saves the *Performance* page. **The `ps_configuration` database table is never updated** at runtime for these settings.

This module reads `parameters.php` directly — the same source PrestaShop's Symfony kernel uses at boot time — so it always reflects the true current state, regardless of multi-shop context (the cache setting is global and applies to all shops identically).

---

## Upgrade events

- Where available, `actionBeforeUpgradeModule` refreshes files before native migrations. The Symfony listener in `config/services.yml` handles `module.upgrade` as a fallback, including on PrestaShop 1.7.8. A late event only helps subsequent loads.
- Integrations can also dispatch `actionModuleUpgradeAfter`. The module skips its own upgrade and processes each target once per request. Direct file copies may bypass all events.
- `src/ModuleFiles.php` invalidates existing PHP, INC and PHTML files under the selected module. It skips symbolic links and reports incomplete scans, including those exceeding 30,000 entries or depth 40.
- Existing full-cache preferences apply when PrestaShop dispatches cache, performance, install or uninstall hooks. The module suppresses automatic full OPcache resets after detecting another module upgrade in the same request.

## License

[Academic Free License 3.0](LICENSE) — © 2009-2026 Tecnoacquisti.com

---

## Support

[https://www.tecnoacquisti.com](https://www.tecnoacquisti.com) · helpdesk@tecnoacquisti.com
