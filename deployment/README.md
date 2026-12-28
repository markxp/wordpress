# Reference Deployment Blueprint & E2E Environment

## This folder is for reference deployment demonstration & local E2E testing

### Application Configuration

* `php-fpm.Dockerfile` and `php-fpm.google-24.Dockerfile` for building PHP 8.5 FPM application container images, including an isolated authoritative classmap autoloader for `health/` (`markxp/health-check`) and `/usr/local/share/health/healthz-readiness.php`.
* `nginx.default.conf.template` (and simplified standalone `nginx.conf`) with reference Nginx security hardening for Bedrock WordPress, including:
  * **Read-Only Public Server & Method-Override Guard**: Restricts the default public server (`server_name _;`) to `GET`, `HEAD`, and `OPTIONS` (`405` for `POST`/`PUT`/`DELETE`/`PATCH`) and rejects any `X-HTTP-Method-Override` request header with `405`.
  * **PHP Query-Key Mangling Defense**: Rejects malformed query parameter names containing `.`, `+`, or `%` before `=` with `400` so attackers cannot smuggle PHP-mangled parameter keys past edge checks.
  * **Anonymous REST Parameter Blocking**: Rejects `_method`, `_embed` (bare or valued), and `_jsonp` query parameters with `403` on the public server.
  * **Query-Parameter Bypass Blocker**: Blocks `?tb`, `?feed`, `?author`, `?author_name`, `?rest_route`, and `?sitemap=users` (`404`) before PHP-FPM while leaving `<permalink>/embed` (`?embed=`) available.
  * **Users Sitemap & Expanded REST Endpoint Blocking**: Blocks `/wp-sitemap-users*.xml` (prior to the general `wp-sitemap` route) and returns `404` for `/wp-json/wp/v2/comments`, `/wp-json/wp/v2/users`, `/wp-json/batch`, `/author`, and canonical admin/login redirect aliases (`/admin`, `/dashboard`, `/login`).
  * **Core Script & Pretty-Permalink Endpoint Blocking**: Blocks `xmlrpc.php`, `wp-login.php`, `wp-comments-post.php`, `wp-cron.php`, `wp-trackback.php`, `/wp-admin/` (except `/wp/wp-admin/admin-ajax.php`), and pretty-permalink `/trackback` and `/feed` routes.
  * **Authenticated Admin Host (`*.run.app`) Exception**: Retains `X-HTTP-Method-Override` and `?_embed` on the `*.run.app` admin server block because Gutenberg (`@wordpress/api-fetch` `httpV1Middleware` and `@wordpress/core-data`) relies on them for authenticated editor requests.
  * **Explicit Front-Controller Whitelist**: Restricts PHP-FPM execution on the public server strictly to `location = /index.php` and `location = /wp/wp-admin/admin-ajax.php`, returning `404` for all other `.php` paths.
  * **OpenTelemetry Tracing**: Exports Nginx request spans to the sidecar collector.
* `otel-config.yaml` for OpenTelemetry Collector configuration.

### Health Probes & Isolated `[health]` PHP-FPM Pool

`php-fpm.docker-entrypoint.sh` writes an isolated `zz-health.conf` PHP-FPM pool (`[health]`, `pm = static`, `pm.max_children = 2`, listening on `PM_HEALTH_LISTEN`, default `127.0.0.1:9002`) so health checks never queue behind saturated `[www]` WordPress workers. Nginx exposes the internal health endpoints on `:8081` (`NGINX_HEALTH_PORT`), restricted strictly to loopback (`127.0.0.1`, `::1`) and link-local (`169.254.0.0/16`) ACLs (`allow all` removed from `/nginx_status`):

* `GET :8081/healthz` (**Startup / Liveness Probe**): Routes via `fpm_health_backend` (`NGINX_HEALTH_BACKEND_HOST=127.0.0.1:9002`) to the `[health]` pool `/ping` endpoint (`200 pong`).
* `GET :8081/healthz-readiness` (**Last-Wall Readiness Probe**): Routes via `fpm_health_backend` to `/usr/local/share/health/healthz-readiness.php` (located outside `web/`, loading only `/var/www/html/health/vendor/autoload.php`). Composes `markxp/health-check` (`TempStorageCheck`, `OpcacheCheck`, `PhpMemoryLimitCheck`, `CgroupMemoryCheck`, `CgroupCpuCheck`) with a pure-PHP FastCGI status check against the `[www]` pool (`PM_STATUS_LISTEN`, default `127.0.0.1:9001`, `QUERY_STRING=json`), returning `200` JSON when passing and failing closed with `503` JSON (`Cache-Control: no-store, no-cache, must-revalidate`) on saturation, backlog, or invalid configuration.
* `GET :8081/readyz`: Backward-compatible liveness alias routed to `fpm_health_backend` `/ping`.
* `GET :8081/nginx_status` & `GET :8081/fpm_status`: Internal diagnostic endpoints restricted to loopback + link-local only.

#### Readiness Probe Environment Tunables (`[health]` Pool)

| Variable | Default | Description |
| --- | --- | --- |
| `PM_HEALTH_LISTEN` | `127.0.0.1:9002` | Isolated PHP-FPM `[health]` pool listen address. |
| `NGINX_HEALTH_BACKEND_HOST` | `127.0.0.1:9002` | Nginx `fpm_health_backend` upstream address. |
| `PM_STATUS_LISTEN` | `127.0.0.1:9001` | `[www]` pool FastCGI status socket inspected by `/healthz-readiness`. |
| `PM_STATUS_PATH` | `/status` | `[www]` pool FastCGI status path (`QUERY_STRING=json`). |
| `HEALTHZ_MAX_MEMORY_RATIO` | `0.85` | Max cgroup v2 working-set memory ratio in `(0.0, 1.0]`. |
| `HEALTHZ_MAX_CPU_RATIO` | `0.90` | Max cgroup v2 CPU utilization ratio in `(0.0, 1.0]`. |
| `HEALTHZ_CPU_MIN_WINDOW_MS` | `100` | Minimum sample window (ms) between cgroup CPU measurements (`>= 1`). |
| `HEALTHZ_PHP_MAX_MEMORY_RATIO` | `0.85` | Max PHP worker `memory_limit` ratio in `(0.0, 1.0]`. |
| `HEALTHZ_TEMP_MIN_FREE_BYTES` | `0` | Optional minimum free bytes required in `/tmp` (`>= 0`). |
| `HEALTHZ_OPCACHE_FAIL_ON_FULL` | `false` | Whether OPcache full + degraded hit rate fails readiness. |
| `HEALTHZ_OPCACHE_MIN_HIT_RATE` | `95.0` | Minimum OPcache hit rate (%) when `HEALTHZ_OPCACHE_FAIL_ON_FULL=true`. |
| `HEALTHZ_FPM_MAX_ACTIVE_RATIO` | `0.90` | Max `[www]` active-to-total worker ratio in `(0.0, 1.0]`. |
| `HEALTHZ_FPM_MAX_LISTEN_QUEUE` | `0` | Max `[www]` pending FastCGI listen queue length (`>= 0`). |

### Database Configuration

* This folder does **not** include a production `mysql` image; the reference stack connects to an external database (e.g. Cloud SQL via `cloud-sql-proxy` Unix socket or TCP).

### Deployment Orchestration Manifests

* `knative.yaml` (Cloud Run / Knative 4-container pod) and `docker-compose.yaml` (local parity stack), plus `docker-compose.test.yaml` for container SAPI smoke testing.
* [`wp-cron-trigger.md`](wp-cron-trigger.md): Zero-cost Google Apps Script (`apps-script-oauth2` + Service Account OIDC token) and Cloud Scheduler guide for triggering `/wp/wp-cron.php` when `DISABLE_WP_CRON=true`.

The `knative` service is fully stateless.
