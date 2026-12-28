# WordPress Security Hardening

A secure-by-default, PSR-4 compliant security plugin for WordPress that systematically mitigates information disclosure, user enumeration, CDN bypasses, and unauthorized API mutations.

---

## Features

### 1. REST API Gatekeeper
* **Anonymous Reads & Preflight Restricted**: Limits anonymous `GET`, `HEAD`, and `OPTIONS` requests to a strict, path-segment-boundary whitelist (no unconditional `OPTIONS` bypass):
  * `/wp/v2/posts`
  * `/wp/v2/pages`
  * `/wp/v2/categories`
  * `/wp/v2/tags`
  * `/wp/v2/types`
  * `/wp/v2/taxonomies`
  * `/wp/v2/media`
* **Path Normalization & Traversal Protection**: Enforces exact prefix matching on the REST URL prefix (preventing `/wp-json-extra` collisions), rejects double-encoding (`%25`), null bytes (`%00`/`\0`), backslashes, and `.`/`..` path segments, collapses repeated slashes, and matches prefixes on path-segment boundaries (blocking `/wp/v2/posts-evil`).
* **HTTP Method Override & Parameter Hardening**: Blocks anonymous `_method` query/body parameters and `X-HTTP-Method-Override` headers (`401 Unauthorized`), and rejects `_embed` and `_jsonp` parameters as defense in depth (`401 Unauthorized`).
* **Anonymous Writes Blocked**: Explicitly blocks all anonymous database write operations (`POST`, `PUT`, `PATCH`, `DELETE`) globally across all endpoints (including comment submission, batch requests `/batch/v1`, and media uploads).
* **User & Comment Endpoint Protection**: Anonymous requests to `/wp/v2/users`, `/wp/v2/users/N`, and `/wp/v2/comments` are strictly blocked.
* **Extensible Whitelist (`security_hardening_allowed_rest_prefixes`)**: Allowlist additional public read-only (`GET`, `HEAD`, `OPTIONS`) route prefixes via the `security_hardening_allowed_rest_prefixes` filter:
  ```php
  add_filter('security_hardening_allowed_rest_prefixes', function (array $prefixes): array {
      $prefixes[] = '/my-custom/v1';
      return $prefixes;
  });
  ```

### 2. Query Parameter Bypass, XML-RPC, Application Passwords & Trackback Blocker
Intercepts initialization (`init` hook at priority 1) and request variable parsing (`request` filter) to block direct query parameter and pretty-permalink bypasses for anonymous requests:
* Malformed/mangled PHP query parameter names containing `.`, `+`, whitespace, or `%` (raw key inspected before `=`, leaving benign parameter values like `?s=hello+world&utm_source=a.b` intact) → Returns `400 Bad Request`
* `?rest_route=` → Returns `400 Bad Request`
* `?_embed` / `?_embed=` and `?_jsonp` / `?_jsonp=` (via query string or `POST`) → Returns `403 Forbidden`
* `?feed=` → Returns `404 Not Found`
* `?author=` and `?author_name=` → Returns `404 Not Found`
* `?tb=` or `/<permalink>/trackback` (`query_vars['tb']`) → Returns `403 Forbidden`
* Disables XML-RPC (`xmlrpc_enabled` → `false`, `xmlrpc_methods` → `[]` at priority `9999`) and removes the `X-Pingback` HTTP header case-insensitively (`wp_headers` at priority `9999`).
* Disables WordPress Application Passwords globally (`wp_is_application_passwords_available` → `false` at priority `9999`).
* Forces `pings_open` to `false` (priority `9999`) and blocks `pre_trackback_post` with `403 Forbidden` so legacy posts with `ping_status = 'open'` in `wp_posts` cannot accept trackback spam.
* Leaves `<permalink>/embed` (`?embed=`) available for oEmbed post previews.

*Note: Complements edge/reverse-proxy path blocks (e.g. `location /feed/`) safely without risk of query string bypasses.*

### 3. Global Feed & User Enumeration Suppression
* **Feeds Disabled**: Disables feeds globally for all posts, pages, taxonomies, comments, and the root site, returning a `404` response.
* **Author Enumeration Blocked**: Returns `404` for `?author=`, `?author_name=`, and `/author/` archive pages, and strips both `author` and `author_name` query variables from query compilation for anonymous visitors.
* **Users Sitemap Removed**: Removes the WordPress core `users` XML sitemap provider (`wp_sitemaps_add_provider` at priority `9999`) so `/wp-sitemap-users-1.xml` and `/?sitemap=users` return `404` and `/wp-sitemap.xml` omits the users sitemap.
* **oEmbed Author Data Stripped**: Strips `author_name` and `author_url` from oEmbed responses (`oembed_response_data` at priority `9999`) for anonymous visitors while keeping embeds functional.

### 4. WordPress Version Hiding
* Removes the `<meta name="generator">` tag from HTML heads and generator strings from RSS templates.
* Replaces WordPress core version query strings (`?ver=X.Y.Z` matching `get_bloginfo('version')`) with a deterministic 8-character HMAC-SHA256 hash using `wp_salt('nonce')` so the core version is concealed while preserving immutable browser cache-busting across WordPress upgrades.

## Status Dashboard

To inspect active protection modules in the WordPress admin dashboard, navigate to **Plugins** and click **Settings** under **WordPress Security Hardening** (`wp-admin/admin.php?page=security-hardening`; intentionally hidden from the sidebar menu).

## Requirements

- WordPress 7.1 or higher
- PHP 8.4 or higher

## Installation

1. Upload the `security-hardening` folder to your WordPress `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.

## License

This project is licensed under the MIT License. See the [LICENSE](LICENSE) file for details.

---

## Standalone Development & Distribution

> **Note:** Composer ignores `require-dev` in `path`/`vcs` dependencies when installed from a parent Bedrock project. To run PHPUnit or Laravel Pint **standalone** inside this plugin directory, first run `composer install` here:

```bash
# Inside the Bedrock monorepo (uses root vendor/ automatically, or local vendor/ if installed):
composer test:container
composer lint:container

# If extracted outside the monorepo (standalone repository):
composer install
composer test
composer lint
```

- **Standalone distribution archive (`security-hardening.zip`)**: Run `composer build:dist` inside this directory to package a standalone `security-hardening.zip` ready for non-Composer WordPress installations.
