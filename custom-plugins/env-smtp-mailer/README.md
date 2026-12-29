# Env SMTP Mailer

A zero-dependency, stateless WordPress plugin that configures WordPress's built-in `PHPMailer` for outbound SMTP delivery using PHP constants or environment variables—with asymmetric instance gating for shared-database architectures.

## Features

- **Zero Runtime Dependencies**: Configures WordPress core's bundled `PHPMailer` directly via `phpmailer_init` with no third-party libraries and no database options storage.
- **Asymmetric Instance Gating**: Requires both `SMTP_ENABLED=true` and a non-empty `SMTP_HOST` to activate. When either is absent or disabled (such as on a public read-only instance sharing a database), **zero** mail hooks are registered.
- **Portable Configuration Resolution**: Reads PHP constants first (such as Bedrock's `config/application.php` after superglobal scrubbing), falling back to `$_ENV` → `$_SERVER` → `getenv()` for standard WordPress installations.
- **Smart Transport Defaults & Guardrails**:
  - Supports `tls`/`starttls` (default, port `587`, `SMTPAutoTLS = true`), `ssl`/`smtps` (port `465`, implicit TLS), and `none`/`off` (port `25`, `SMTPAutoTLS = false`).
  - Validates explicit `SMTP_PORT` (`1..65535`) and clamps `SMTP_TIMEOUT` (`1..120`, default `15`).
  - Supports explicit `SMTP_AUTH` or automatically infers authentication when `SMTP_USERNAME` is non-empty, assigning credentials only when `SMTPAuth` is `true`.
  - Validates `SMTP_FROM` before applying `wp_mail_from` and supports `SMTP_FROM_NAME` via `wp_mail_from_name`.
- **Sanitized Failure Observability**: Hooks `wp_mail_failed` to log the error code, recipient count, and redacted error message to `error_log()` without ever logging usernames, passwords, recipient addresses, or message bodies.
- **Read-Only Admin Diagnostics**: Displays an `● Instance: ON` / `○ Instance: OFF` status badge on **Plugins** and a hidden status screen (`wp-admin/admin.php?page=env-smtp-mailer`, requiring `manage_options`) showing sanitized effective configuration and `Set` / `Missing` indicators for credentials.

## Configuration

Set the following constants (e.g. via Bedrock `config/application.php` or `wp-config.php`) or environment variables on instances that should send outbound mail:

| Variable | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `SMTP_ENABLED` | `bool` | `false` | Master switch; must be `true` to register mail hooks. |
| `SMTP_HOST` | `string` | *(required)* | SMTP server hostname (e.g. `smtp.example.com`). |
| `SMTP_PORT` | `int` | `587` / `465` / `25` | Explicit TCP port (`1..65535`); inferred from `SMTP_ENCRYPTION` if unset or invalid. |
| `SMTP_ENCRYPTION` | `string` | `tls` | Transport security: `tls` / `starttls`, `ssl` / `smtps`, or `none` / `off`. |
| `SMTP_AUTH` | `bool` | *(inferred)* | Explicit SMTP auth toggle; defaults to `true` when `SMTP_USERNAME` is non-empty. |
| `SMTP_USERNAME` | `string` | `""` | SMTP authentication username (used only when auth is enabled). |
| `SMTP_PASSWORD` | `string` | `""` | SMTP authentication password (used only when auth is enabled). |
| `SMTP_FROM` | `string` | *(WordPress default)* | Validated sender email address for `wp_mail_from`. |
| `SMTP_FROM_NAME` | `string` | *(WordPress default)* | Sender display name for `wp_mail_from_name`. |
| `SMTP_HOSTNAME` | `string` | *(auto)* | Optional FQDN sent in SMTP `EHLO`/`HELO`. |
| `SMTP_TIMEOUT` | `int` | `15` | SMTP connection timeout in seconds (clamped to `1..120`). |

## Extensibility (Hooks)

### `env_smtp_mailer_config` (Filter)
Modify the non-secret SMTP configuration array (`host`, `port`, `encryption`, `smtp_secure`, `smtp_auto_tls`, `auth`, `timeout`, `hostname`) before it is applied to `PHPMailer`:

```php
add_filter('env_smtp_mailer_config', function (array $config): array {
    $config['timeout'] = 30;
    return $config;
});
```

### `env_smtp_mailer_phpmailer_init` (Action)
Runs immediately after `EnvSmtpMailer\Plugin` finishes configuring `$phpmailer`:

```php
add_action('env_smtp_mailer_phpmailer_init', function (\PHPMailer\PHPMailer\PHPMailer $phpmailer): void {
    $phpmailer->SMTPKeepAlive = true;
});
```

## Requirements

- WordPress 7.1 or higher
- PHP 8.4 or higher

## Installation

1. Upload the `env-smtp-mailer` folder to your WordPress `/wp-content/plugins/` directory (or require `markxp/env-smtp-mailer` via Composer).
2. Configure `SMTP_ENABLED=true`, `SMTP_HOST`, and any optional `SMTP_*` variables in your environment or `wp-config.php`.
3. Activate the plugin through the **Plugins** menu in WordPress.

## License

This project is licensed under the MIT License. See the [LICENSE](LICENSE) file for details.

---

## Standalone Development & Distribution

> **Note:** Composer ignores `require-dev` in `path`/`vcs` dependencies when installed from a parent Bedrock project. To run PHPUnit or Laravel Pint **standalone** inside this plugin directory, first run `composer install` here:

```bash
# Inside the Bedrock monorepo (uses root vendor/ automatically, or local vendor/ if installed):
composer test:container
composer lint:container
composer test:sapi:container

# If extracted outside the monorepo (standalone repository):
composer install
composer test
composer lint
```

- **Standalone distribution archive (`env-smtp-mailer.zip`)**: Run `composer build:dist` inside this directory to package a standalone `env-smtp-mailer.zip` ready for non-Composer WordPress installations.
