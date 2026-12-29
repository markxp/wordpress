=== Env SMTP Mailer ===
Contributors: markxp
Tags: smtp, email, wp_mail, phpmailer, environment, stateless
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 8.4
Stable tag: 1.0.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Zero-dependency, environment-driven SMTP transport for WordPress wp_mail() controlled by PHP constants or environment variables.

== Description ==

Env SMTP Mailer configures WordPress core's PHPMailer for outbound SMTP delivery entirely via PHP constants or environment variables, without storing credentials or settings in the WordPress database.

=== Key Features ===
* **Asymmetric Instance Gating**: Registers mail hooks only when `SMTP_ENABLED=true` and `SMTP_HOST` is non-empty, allowing paired instances sharing a database to remain dormant or active independently.
* **Flexible Transport Configuration**: Supports `tls`/`starttls` (587), `ssl`/`smtps` (465), and `none`/`off` (25), explicit or inferred `SMTP_AUTH`, validated `SMTP_PORT` (`1..65535`), clamped `SMTP_TIMEOUT` (`1..120`), optional `SMTP_HOSTNAME`, and sender overrides (`SMTP_FROM`, `SMTP_FROM_NAME`).
* **Sanitized Failure Logging**: Logs error codes, recipient counts, and redacted diagnostics on `wp_mail_failed` without exposing credentials or message contents.
* **Extensible Hooks**: Provides the `env_smtp_mailer_config` filter and `env_smtp_mailer_phpmailer_init` action.
* **Read-Only Status Page**: Displays instance status on the Plugins screen and a hidden admin status page (`manage_options`) with `Set` / `Missing` credential indicators.

== Installation ==

1. Upload the `env-smtp-mailer` folder to the `/wp-content/plugins/` directory.
2. Configure `SMTP_ENABLED=true`, `SMTP_HOST`, and any optional `SMTP_*` constants or environment variables on your hosting platform.
3. Activate the plugin through the 'Plugins' menu in WordPress, and optionally inspect effective runtime status via **Settings** under **Env SMTP Mailer**.

== Changelog ==

= 1.0.0 =
* Initial release with environment-driven SMTP configuration, asymmetric instance gating, sanitized failure logging, and read-only status diagnostics.
