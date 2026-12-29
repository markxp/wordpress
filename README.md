# WordPress for nerdy

A low-level, cost-optimized, and environment-agnostic WordPress codebase built on [Roots Bedrock](https://github.com/roots/bedrock).

---

## Core Goal & Motivation

Hosting a decoupled, production-grade WordPress site on modern cloud infrastructure (such as Google Cloud) frequently incurs a continuous **"GCLB tax"**—paying minimum hourly forwarding-rule fees for Google Cloud Load Balancing (Application Load Balancers) solely to handle URL path routing, SSL termination, or backend separation.

This repository is purpose-built to eliminate that overhead by standardizing on the **Twin-Service pattern** on serverless compute (e.g. Google Cloud Run):

* **Twin-Service Decoupling Without L7 Load Balancers**: Rather than paying for an ALB to route `/wp-admin` vs public traffic, the site runs as paired Cloud Run services:
  * **Reader Service**: Public-facing, stateless, heavily cached, stripped of attack vectors, and optimized for anonymous visitors.
  * **Editor Service**: Isolated behind Google Cloud Identity-Aware Proxy (IAP) using `iap-auth-shield`, dedicated to administrative workflows, Site Kit OAuth handshakes, and content authoring for editors.
* **Strict Statelessness**: Media is stored in Google Cloud Storage (`wp-stateless`), encryption keys and configuration are loaded purely from environment variables, and distributed tracing is auto-instrumented via OpenTelemetry.

While infrastructure targets may evolve, maintaining a resilient, highly observable WordPress architecture without cloud load balancer cost locks is the explicit goal of this repository.

---

## Plugin Suite

### Third-Party Plugins
Managed via Composer or official Google vendor archives:
* **`google-site-kit`**: Official Google plugin for Search Console, Analytics 4, PageSpeed Insights, and Consent Mode v2 (installed via Composer: `wp-plugin/google-site-kit`).
* **`google-site-kit-dev-settings`**: Official Google [Site Kit helper plugin](https://sitekit.withgoogle.com/documentation/how-tos/staging/) (downloaded from [`https://sitekit.withgoogle.com/service/download/google-site-kit-dev-settings.zip`](https://sitekit.withgoogle.com/service/download/google-site-kit-dev-settings.zip)) enabling Custom Site URL and Search Console property overrides for decoupled staging and Twin-Service architectures.
* **`wp-stateless`**: Media offloader by Usability Dynamics storing uploads in Google Cloud Storage buckets (installed via Composer: `wp-plugin/wp-stateless`).

### Custom (Homemade) Plugins
Purpose-built plugins developed in this codebase as layered Composer packages under `custom-plugins/` (installed into `web/app/plugins/` via Composer `path` repository). Refer to each plugin's individual `README.md` for in-depth architecture, configuration, standalone testing/packaging, and hook references:
* **`iap-auth-shield`** ([`custom-plugins/iap-auth-shield/README.md`](custom-plugins/iap-auth-shield/README.md)): Authenticates users against Google Cloud Identity-Aware Proxy (IAP) JWT assertions and enforces a REST API firewall on protected administrative instances.
* **`env-smtp-mailer`** ([`custom-plugins/env-smtp-mailer/README.md`](custom-plugins/env-smtp-mailer/README.md)): Zero-dependency, environment-driven SMTP transport for `wp_mail()` controlled by PHP constants or environment variables with asymmetric instance gating and read-only status diagnostics.
* **`security-hardening`** ([`custom-plugins/security-hardening/README.md`](custom-plugins/security-hardening/README.md)): Restricts anonymous REST API access, strips user enumeration vectors, suppresses RSS/Atom feeds for unauthenticated visitors, and cleans WordPress generator version tags.
  * *Extensibility*: Both security plugins provide independent, plugin-namespaced filter hooks (`iap_auth_shield_api_whitelist` and `security_hardening_allowed_rest_prefixes`) to allowlist custom public REST routes without cross-plugin coupling.
* **`http-103-early-hints`** ([`custom-plugins/http-103-early-hints/README.md`](custom-plugins/http-103-early-hints/README.md)): Stateless generator for CDN HTTP 103 Early Hints and `Link` preload headers.
* **`remove-wp-default-link-header`** ([`custom-plugins/remove-wp-default-link-header/README.md`](custom-plugins/remove-wp-default-link-header/README.md)): Cleans redundant WordPress core REST API and RSD `<link>` headers from HTTP responses.
* **`auto-meta-description`** ([`custom-plugins/auto-meta-description/README.md`](custom-plugins/auto-meta-description/README.md)): Emits a clean `<meta name="description">` tag in `wp_head` using the post excerpt, block content summary, taxonomy description, or site tagline.
* **`modern-site-icons`** ([`custom-plugins/modern-site-icons/README.md`](custom-plugins/modern-site-icons/README.md)): Emits modern multi-format favicon and Web App Manifest `<link>` tags via `site_icon_meta_tags` when static icon assets exist at the web root.

---

## Configuration & Environment Variables

Configurations are defined in `config/application.php` and loaded using [`phpdotenv`](https://github.com/phpdotenv/phpdotenv) (`vlucas/phpdotenv`) and `oscarotero/env`.

> [!IMPORTANT]
> **Environment Variable Loading & Security**:
> Settings can be supplied via `.env` / `.env.local` files or container environment variables, with container variables taking precedence over `.env` files. Because PHP-FPM defaults to `clear_env = yes`, container variables must be forwarded in the FPM pool configuration (`clear_env = no` or `env[KEY] = $KEY`) to reach PHP, and all managed secrets and settings are scrubbed from `$_ENV` and `$_SERVER` after WordPress constants are applied.
>
> See [`docs/environment-variables.md`](docs/environment-variables.md) for precedence rules, `variables_order = "GPCS"` internals, managed key groups, and runtime scrubbing details.

### Site URL Configuration (`WP_HOME`, `WP_SITEURL`)

WordPress requires canonical home and site URLs. In this repository, URL resolution uses the following precedence:

1. **Primary: Dynamic Request Host (HTTP Web Requests)**:
   For incoming HTTP requests, `config/application.php` validates `HTTP_X_FORWARDED_HOST` / `HTTP_HOST` against `/^(?:\[[a-f0-9:]+\]|[a-z0-9.-]+)(?::\d+)?\z/i` and dynamically resolves `WP_HOME` and `WP_SITEURL` from the validated host and `HTTP_X_FORWARDED_PROTO` (ignoring empty `HTTP_X_FORWARDED_HOST`, unsetting malformed host headers, and falling back to `WP_HOME` if validation fails):
   ```php
   $protocol = (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ? 'https' : 'http';
   $dynamic_home = "{$protocol}://{$http_host}";
   Config::define('WP_HOME', $dynamic_home);
   Config::define('WP_SITEURL', "{$dynamic_home}/wp");
   ```
   * **Optional in `.env` for Web Traffic**: Omitting `WP_HOME` and `WP_SITEURL` in `.env` will **not** crash web requests because the incoming request host is evaluated first.
   * **Security Best Practice**: Ensure the upstream reverse proxy (e.g. Nginx, Cloud Run) strictly controls the `Host` header (`proxy_set_header Host $host;` and trusted `set_real_ip_from`) to prevent HTTP Host Header Poisoning attacks.

2. **Fallback: Configuration File / Environment Variables (CLI Calls)**:
   Background jobs, WP-CLI executions, and cron tasks run without an HTTP request context (`$_SERVER['HTTP_HOST']` is unset). For these calls, `config/application.php` falls back to the values defined in `.env` or system environment variables:
   ```bash
   WP_HOME=https://example.com
   WP_SITEURL=${WP_HOME}/wp # optional, defaults to ${WP_HOME}/wp
   ```

### Serverless Optimization & Background Jobs (`DISABLE_WP_CRON=true`)
* **`DISABLE_WP_CRON=true`**: **Serverless Best Practice**. Native WP-Cron triggers opportunistically on visitor HTTP requests (`POST /wp/wp-cron.php`), which stalls on serverless platforms due to request-scoped CPU throttling, scale-to-zero behavior, and concurrent duplicate executions.
* **`WP_POST_REVISIONS`**: Integer limit on post revisions (e.g. `5` or `10`) to prevent database table bloat on managed relational databases.

> [!WARNING]
> **Manual WP-Cron Trigger Required When `DISABLE_WP_CRON=true`**:
> Even when visitor-triggered WP-Cron is disabled, WordPress Core and plugins still enqueue scheduled tasks into the autoloaded `cron` option in `wp_options`. You **must** trigger `/wp/wp-cron.php?doing_wp_cron` periodically via an external scheduler targeting your writable (`editor`) instance; otherwise, expired transients (`delete_expired_transients`), stale 7-day `auto-draft` posts, 30-day trashed items, and scheduled post publications will never process and will bloat `wp_options` and `wp_posts`.
>
> See [`deployment/wp-cron-trigger.md`](deployment/wp-cron-trigger.md) for recommended cost-effective implementations (including a zero-cost Google Apps Script OIDC cron trigger and Cloud Scheduler setup).

### Environment & Database Settings
* `WP_ENV`: Environment identifier (`development`, `staging`, `production`, `local`).
* `DATABASE_URL`: Full database DSN (e.g. `mysql://user:pass@127.0.0.1:3306/db_name`), OR individual variables:
  * `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST`.

### WordPress Salts & Encryption Keys
* `AUTH_KEY`, `SECURE_AUTH_KEY`, `LOGGED_IN_KEY`, `NONCE_KEY`
* `AUTH_SALT`, `SECURE_AUTH_SALT`, `LOGGED_IN_SALT`, `NONCE_SALT`
* **Google Site Kit Integration**:
  * `GOOGLESITEKIT_ENCRYPTION_KEY` & `GOOGLESITEKIT_ENCRYPTION_SALT` (*Optional*): Site Kit encrypts stored OAuth refresh tokens in the database using AES-256-CTR. By default, Site Kit automatically falls back to standard WordPress `LOGGED_IN_KEY` and `LOGGED_IN_SALT`. Setting dedicated `GOOGLESITEKIT_ENCRYPTION_*` keys in `.env` is optional, but if specified, **must remain identical across all services sharing the database** (e.g. Reader and Editor services) so tokens can be decrypted consistently across pods.
  * *Sign in with Google (Login Helper)*: If enabling Site Kit's "Sign in with Google" module for frontend users or subscribers on the Reader service, configure a separate OAuth 2.0 Web Client ID in Google Cloud Console with the Reader origin, distinct from administrative reporting credentials.

### Media Offload (`WP_STATELESS_*`)
* **Automatic Constant Mapping**: Any valid uppercase `WP_STATELESS_*` variable (`/^WP_STATELESS_[A-Z0-9_]+$/`) present in `$_ENV` or `$_SERVER` (e.g. `WP_STATELESS_MEDIA_MODE`, `WP_STATELESS_MEDIA_BUCKET`, `WP_STATELESS_MEDIA_ROOT_DIR`, `WP_STATELESS_SKIP_ACL_SET`) is automatically mapped to a corresponding WordPress constant in `config/application.php` (skipping empty-string and `null` values while preserving boolean `false` and integer `0`).
* **Service Account Credential Scrubbing**: All `WP_STATELESS_*` variables (including `WP_STATELESS_MEDIA_JSON_KEY`) are defined as constants for `wp-stateless` initialization and immediately scrubbed from `$_ENV` and `$_SERVER` after `Config::apply()` so raw Google Cloud service account keys and media settings are never exposed in runtime superglobals.

### Observability (OpenTelemetry)
* `OTEL_SERVICE_NAME`: Service identifier (e.g. `wordpress-reader` or `wordpress-editor`).
* `OTEL_EXPORTER_OTLP_PROTOCOL`: `grpc` (default).
* `OTEL_EXPORTER_OTLP_ENDPOINT`: Collector endpoint (default: `http://localhost:4317`).

---

## Container Health Check Modules (`health/`)

The [`health/`](health/composer.json) directory provides a standalone, zero-dependency Composer PSR-4 library (`markxp/health-check`, `"type": "library"`) for **container-local Liveness and Readiness probes**, independent of both WordPress (`wp-load.php`) and the root WordPress runtime (`vendor/autoload.php`).

* **Why an isolated `health/` Composer package instead of root `vendor/autoload.php`**: Root `vendor/autoload.php` eagerly executes `autoload.files` across all WordPress dependencies—including `open-telemetry/opentelemetry-auto-wordpress` and the OpenTelemetry SDK/gRPC transport—which hooks WordPress internals and initializes telemetry exporters on every probe tick. Keeping `markxp/health-check` out of root `require` lets deployments generate an isolated, classmap-authoritative autoloader (`health/vendor/autoload.php`) with zero runtime dependencies, running across **PHP-FPM**, **FrankenPHP**, **RoadRunner**, **Apache**, or CLI scripts.
* **Non-cascading & Deployment-agnostic**: `health/` never queries MySQL, Cloud SQL, or Google Cloud Storage (avoiding cascading fleet restarts during transient downstream blips), and never reads global WordPress constants or environment variables directly. Every check module accepts pure typed constructor parameters with sensible defaults so each deployment can wire configuration (via WordPress constants, `.env`, `php-fpm.conf`, or container env vars) and compose Liveness vs. Readiness policies freely.

### WordPress Container Signal Guide

| Probe Intent | Signals to Check | Signals to Ignore (Normal in WordPress) |
| :--- | :--- | :--- |
| **Liveness** *(Restart only on permanent local corruption)* | • Scratch storage unwritable / `ENOSPC` (`TempStorageCheck`)<br>• Wedged OPcache restart while `cache_full` (`OpcacheCheck`) | • Transient upstream DB/GCS/OAuth errors<br>• Short CPU bursts during template/block rendering |
| **Readiness** *(Shed new traffic with `503` while draining in-flight work)* | • Container working-set RAM near limit (`CgroupMemoryCheck`)<br>• Sustained CPU quota saturation (`CgroupCpuCheck`)<br>• PHP worker `memory_limit` pressure (`PhpMemoryLimitCheck`)<br>• Runtime-specific worker/queue checks added by your deployment | • High raw `memory.current` from Linux `inactive_file` page cache<br>• Pre-allocated OPcache SHM plateauing when `oom_restarts = 0`<br>• Cumulative historical counters (`max children reached`, `slow requests`) |

### Available Modules

| Class | Purpose | Constructor Defaults & Behavior |
| :--- | :--- | :--- |
| `Health\HealthEvaluator` | Evaluates any `iterable<Health\CheckInterface>` and returns a `Health\HealthReport` | `new HealthEvaluator(iterable $checks)` — `isPassing()` is `true` when no check returns `CheckStatus::Unhealthy` (`Skipped` passes). |
| `Health\Checks\TempStorageCheck` | Verifies scratch directory write + unlink (e.g. PHP uploads, `wp_tempnam()`, `Imagick`) and optional free space | `(?string $directory = null, ?int $minFreeBytes = null)` — defaults to `sys_get_temp_dir()` and `0`; throws `InvalidCheckConfigException` on invalid directory paths or negative thresholds. |
| `Health\Checks\OpcacheCheck` | Detects wedged OPcache restarts (`restart_pending && cache_full`) or optional full-cache hit-rate degradation | `(?bool $failOnCacheFull = null, ?float $minHitRateWhenFull = null)` — defaults to `false` and `95.0`; returns `Skipped` if OPcache is disabled/restricted. |
| `Health\Checks\PhpMemoryLimitCheck` | Measures per-process `memory_get_usage(true)` against PHP `memory_limit` | `(?float $maxRatio = null, ?int $currentUsageBytes = null, ?string $memoryLimitRaw = null)` — defaults to `0.85`; returns `Skipped` when `memory_limit` is `-1` and throws `InvalidCheckConfigException` on invalid ratios or limits. |
| `Health\Checks\CgroupMemoryCheck` | Measures Linux cgroup v2 working-set RAM (`max(0, memory.current - inactive_file) / memory.max`) | `(?float $maxRatio = null, ?string $cgroupPath = null)` — defaults to `0.85` and unified cgroup v2 `/proc/self/cgroup` (`0::<path>`) under `/sys/fs/cgroup`; returns `Skipped` only when `memory.max` is `"max"`, and throws `InvalidCheckConfigException` on missing/non-v2 cgroups or invalid arguments. |
| `Health\Checks\CgroupCpuCheck` | Measures zero-sleep Linux cgroup v2 CPU quota utilization across probe intervals (`cpu.stat` / `cpu.max`) | `(?float $maxRatio = null, ?int $minWindowMs = null, ?string $cgroupPath = null, ?string $stateFile = null)` — defaults to `0.90`, `100` ms, and cgroup v2; returns `Skipped` only when `cpu.max` quota is `"max"`, and throws `InvalidCheckConfigException` on missing/non-v2 cgroups or invalid arguments. |

### Deployment Composition Example

During container build (offline, zero network packages needed), generate an isolated authoritative autoloader for `health/`:

```bash
composer dump-autoload --working-dir=/var/www/html/health --no-dev --classmap-authoritative
```

Your deployment (e.g. an internal Nginx `:8081` FastCGI location, FrankenPHP worker route, or sidecar script) then decides how to resolve configuration and combine checks:

```php
<?php

declare(strict_types=1);

require_once '/var/www/html/health/vendor/autoload.php';

use Health\Checks\CgroupCpuCheck;
use Health\Checks\CgroupMemoryCheck;
use Health\Checks\OpcacheCheck;
use Health\Checks\TempStorageCheck;
use Health\HealthEvaluator;

$evaluator = new HealthEvaluator([
    new TempStorageCheck(),
    new OpcacheCheck(),
    new CgroupMemoryCheck(maxRatio: defined('HEALTH_MAX_MEMORY_RATIO') ? (float) HEALTH_MAX_MEMORY_RATIO : 0.85),
    new CgroupCpuCheck(maxRatio: defined('HEALTH_MAX_CPU_RATIO') ? (float) HEALTH_MAX_CPU_RATIO : 0.90),
]);

$report = $evaluator->evaluate();

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Content-Type: application/json');
http_response_code($report->isPassing() ? 200 : 503);
echo json_encode($report->toArray(), JSON_THROW_ON_ERROR);
```

---

## Developer Workflows

```bash
# Run overall unit test suite (via Podman/Docker container)
composer test:container

# Run each custom plugin/theme test suite independently
composer test:plugins:container

# Run a single plugin/theme's unit tests independently (from root or inside custom-plugins/<slug>/)
composer test:plugin:container iap-auth-shield
# or: (cd custom-plugins/iap-auth-shield && composer test:container)

# Run code style linter (Laravel Pint - PSR-12)
composer lint:container

# Fix code style
composer lint:fix:container
```
