<?php

/**
 * Main Plugin Class - Configures WordPress PHPMailer for SMTP delivery using PHP constants or environment variables.
 *
 * @package EnvSmtpMailer
 */

declare(strict_types=1);

namespace EnvSmtpMailer;

if (!defined('ABSPATH')) {
    exit;
}

class Plugin
{
    public const int DEFAULT_TIMEOUT = 15;
    public const int MIN_TIMEOUT = 1;
    public const int MAX_TIMEOUT = 120;

    public function __construct()
    {
        if (is_admin()) {
            add_action('admin_menu', [$this, 'register_admin_menu']);
            add_filter('plugin_action_links_' . plugin_basename(__DIR__ . '/../env-smtp-mailer.php'), [$this, 'add_action_links']);
            add_action('after_plugin_row_' . plugin_basename(__DIR__ . '/../env-smtp-mailer.php'), [$this, 'render_plugin_row_status'], 10, 2);
        }

        // Asymmetric adapter gating: register zero mail hooks unless SMTP_ENABLED=true and SMTP_HOST is non-empty.
        if ($this->is_instance_on()) {
            add_action('phpmailer_init', [$this, 'configure_phpmailer'], 10, 1);
            add_filter('wp_mail_from', [$this, 'filter_mail_from'], 10, 1);
            add_filter('wp_mail_from_name', [$this, 'filter_mail_from_name'], 10, 1);
            add_action('wp_mail_failed', [$this, 'log_mail_failure'], 10, 1);
        }
    }

    /**
     * Resolve configuration from WordPress constants first, falling back to $_ENV, $_SERVER,
     * and getenv() for non-Bedrock standalone portability.
     */
    protected function resolve_env_value(string $name, bool $trim = true): string
    {
        if (defined($name)) {
            $val = constant($name);
            if (is_bool($val)) {
                return $val ? 'true' : 'false';
            }
            if ($val === null) {
                return '';
            }

            $str = (string) $val;

            return $trim ? trim($str) : $str;
        }

        if (array_key_exists($name, $_ENV) && is_scalar($_ENV[$name])) {
            $val = $_ENV[$name];
            $str = is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;
            $str = $trim ? trim($str) : $str;
            if ($str !== '') {
                return $str;
            }
        }

        if (array_key_exists($name, $_SERVER) && is_scalar($_SERVER[$name])) {
            $val = $_SERVER[$name];
            $str = is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;
            $str = $trim ? trim($str) : $str;
            if ($str !== '') {
                return $str;
            }
        }

        $env = getenv($name);
        if ($env !== false) {
            $str = $trim ? trim((string) $env) : (string) $env;
            if ($str !== '') {
                return $str;
            }
        }

        return '';
    }

    /**
     * Check if SMTP_ENABLED is truthy on this instance.
     */
    public function is_env_enabled(): bool
    {
        return filter_var($this->resolve_env_value('SMTP_ENABLED'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Check if a non-empty SMTP_HOST is configured.
     */
    public function is_host_configured(): bool
    {
        return $this->resolve_env_value('SMTP_HOST') !== '';
    }

    /**
     * Check effective instance operational state.
     */
    public function is_instance_on(): bool
    {
        return $this->is_env_enabled() && $this->is_host_configured();
    }

    /**
     * Resolve encryption mode, PHPMailer SMTPSecure, SMTPAutoTLS, and inferred default port.
     *
     * @return array{encryption: string, smtp_secure: string, smtp_auto_tls: bool, default_port: int}
     */
    public function resolve_encryption_settings(?string $raw_mode = null): array
    {
        $mode = strtolower(trim($raw_mode ?? $this->resolve_env_value('SMTP_ENCRYPTION')));

        $startTls = defined('\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS')
            ? (string) constant('\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS')
            : 'tls';
        $smtps = defined('\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS')
            ? (string) constant('\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS')
            : 'ssl';

        return match ($mode) {
            'ssl', 'smtps' => [
                'encryption' => 'ssl',
                'smtp_secure' => $smtps,
                'smtp_auto_tls' => false,
                'default_port' => 465,
            ],
            'none', 'off' => [
                'encryption' => 'none',
                'smtp_secure' => '',
                'smtp_auto_tls' => false,
                'default_port' => 25,
            ],
            default => [
                'encryption' => 'tls',
                'smtp_secure' => $startTls,
                'smtp_auto_tls' => true,
                'default_port' => 587,
            ],
        };
    }

    /**
     * Validate an explicit port number in 1..65535, falling back to the inferred default port.
     */
    protected function validate_port(mixed $raw_port, int $default_port): int
    {
        if ($raw_port === null || $raw_port === '') {
            return $default_port;
        }

        $parsed = filter_var($raw_port, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < 1 || $parsed > 65535) {
            return $default_port;
        }

        return $parsed;
    }

    /**
     * Resolve SMTP authentication toggle (explicit SMTP_AUTH if set, else true iff SMTP_USERNAME is non-empty).
     */
    public function resolve_auth(): bool
    {
        $raw_auth = $this->resolve_env_value('SMTP_AUTH');
        if ($raw_auth !== '') {
            return filter_var($raw_auth, FILTER_VALIDATE_BOOLEAN);
        }

        return $this->resolve_env_value('SMTP_USERNAME') !== '';
    }

    /**
     * Resolve SMTP connection timeout in seconds, clamped to 1..120 (default 15).
     */
    public function resolve_timeout(mixed $raw_timeout = null): int
    {
        $value = $raw_timeout ?? $this->resolve_env_value('SMTP_TIMEOUT');
        if ($value === null || $value === '') {
            return self::DEFAULT_TIMEOUT;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            return self::DEFAULT_TIMEOUT;
        }

        return max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $parsed));
    }

    /**
     * Build the non-secret runtime SMTP configuration array.
     *
     * @return array{
     *     host: string,
     *     port: int,
     *     encryption: string,
     *     smtp_secure: string,
     *     smtp_auto_tls: bool,
     *     auth: bool,
     *     timeout: int,
     *     hostname: string
     * }
     */
    public function get_smtp_config(): array
    {
        $encryption = $this->resolve_encryption_settings();
        $port = $this->validate_port($this->resolve_env_value('SMTP_PORT'), $encryption['default_port']);

        return [
            'host' => $this->resolve_env_value('SMTP_HOST'),
            'port' => $port,
            'encryption' => $encryption['encryption'],
            'smtp_secure' => $encryption['smtp_secure'],
            'smtp_auto_tls' => $encryption['smtp_auto_tls'],
            'auth' => $this->resolve_auth(),
            'timeout' => $this->resolve_timeout(),
            'hostname' => $this->resolve_env_value('SMTP_HOSTNAME'),
        ];
    }

    /**
     * Configure WordPress PHPMailer instance for SMTP transport on `phpmailer_init`.
     *
     * @param object $phpmailer WordPress PHPMailer instance.
     */
    public function configure_phpmailer(object $phpmailer): void
    {
        $default_config = $this->get_smtp_config();
        $filtered_config = apply_filters('env_smtp_mailer_config', $default_config);
        $is_filtered_array = is_array($filtered_config);
        $config = $is_filtered_array ? array_merge($default_config, $filtered_config) : $default_config;

        // If a filter changed encryption without manually overriding smtp_secure, re-derive transport defaults.
        if (
            isset($config['encryption'])
            && is_string($config['encryption'])
            && strtolower(trim($config['encryption'])) !== $default_config['encryption']
            && ($config['smtp_secure'] ?? $default_config['smtp_secure']) === $default_config['smtp_secure']
        ) {
            $derived = $this->resolve_encryption_settings($config['encryption']);
            $config['smtp_secure'] = $derived['smtp_secure'];

            $filter_changed_auto_tls = $is_filtered_array
                && array_key_exists('smtp_auto_tls', $filtered_config)
                && $filtered_config['smtp_auto_tls'] !== $default_config['smtp_auto_tls'];
            if (!$filter_changed_auto_tls) {
                $config['smtp_auto_tls'] = $derived['smtp_auto_tls'];
            }

            $has_explicit_env_port = $this->validate_port($this->resolve_env_value('SMTP_PORT'), 0) !== 0;
            $filter_changed_port = $is_filtered_array
                && array_key_exists('port', $filtered_config)
                && $filtered_config['port'] !== $default_config['port'];
            if (!$has_explicit_env_port && !$filter_changed_port) {
                $config['port'] = $derived['default_port'];
            }
        }

        $host = trim((string) preg_replace('/[\r\n]+/', '', (string) ($config['host'] ?? '')));
        if ($host === '') {
            $host = trim((string) preg_replace('/[\r\n]+/', '', $default_config['host']));
        }

        $phpmailer->isSMTP();
        $phpmailer->Host = $host;
        $phpmailer->Port = $this->validate_port($config['port'] ?? null, $default_config['port']);
        $phpmailer->SMTPSecure = (string) ($config['smtp_secure'] ?? $default_config['smtp_secure']);
        $phpmailer->SMTPAutoTLS = (bool) ($config['smtp_auto_tls'] ?? $default_config['smtp_auto_tls']);

        $smtp_auth = (bool) ($config['auth'] ?? $default_config['auth']);
        $phpmailer->SMTPAuth = $smtp_auth;
        if ($smtp_auth) {
            $phpmailer->Username = $this->resolve_env_value('SMTP_USERNAME');
            $phpmailer->Password = $this->resolve_env_value('SMTP_PASSWORD', false);
        }

        $phpmailer->Timeout = $this->resolve_timeout($config['timeout'] ?? null);

        $hostname = trim((string) preg_replace('/[\r\n]+/', '', (string) ($config['hostname'] ?? '')));
        if ($hostname !== '') {
            $phpmailer->Hostname = $hostname;
        }

        do_action('env_smtp_mailer_phpmailer_init', $phpmailer);
    }

    /**
     * Validate an email address via WordPress is_email() when available, else filter_var().
     */
    protected function is_valid_email(string $email): bool
    {
        if ($email === '') {
            return false;
        }

        if (function_exists('is_email')) {
            return (bool) is_email($email);
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Override sender email address on `wp_mail_from` when SMTP_FROM is set and valid.
     */
    public function filter_mail_from(string $from_email): string
    {
        $smtp_from = $this->resolve_env_value('SMTP_FROM');
        if ($smtp_from !== '' && $this->is_valid_email($smtp_from)) {
            return $smtp_from;
        }

        return $from_email;
    }

    /**
     * Override sender display name on `wp_mail_from_name` when SMTP_FROM_NAME is non-empty.
     */
    public function filter_mail_from_name(string $from_name): string
    {
        $smtp_from_name = trim((string) preg_replace('/[\r\n]+/', ' ', $this->resolve_env_value('SMTP_FROM_NAME')));
        if ($smtp_from_name !== '') {
            return $smtp_from_name;
        }

        return $from_name;
    }

    /**
     * Log sanitized mail delivery failure diagnostics on `wp_mail_failed` without leaking secrets or message bodies.
     */
    public function log_mail_failure(mixed $wp_error): void
    {
        if (!is_object($wp_error) || !method_exists($wp_error, 'get_error_code') || !method_exists($wp_error, 'get_error_message')) {
            return;
        }

        $code = $this->sanitize_log_text((string) $wp_error->get_error_code());
        $message = $this->sanitize_log_text((string) $wp_error->get_error_message());
        $data = method_exists($wp_error, 'get_error_data') ? $wp_error->get_error_data() : [];

        $recipient_count = 0;
        if (is_array($data) && isset($data['to'])) {
            if (is_array($data['to'])) {
                $recipient_count = count($data['to']);
            } elseif (is_string($data['to']) && trim($data['to']) !== '') {
                $recipient_count = count(array_filter(array_map('trim', explode(',', $data['to']))));
            }
        }

        $this->write_error_log(sprintf(
            '[env-smtp-mailer] wp_mail failed (code=%s, recipients=%d): %s',
            $code !== '' ? $code : 'unknown',
            $recipient_count,
            $message !== '' ? $message : 'No error message provided.'
        ));
    }

    /**
     * Strip control characters/newlines and redact configured credentials (raw and base64) from log strings.
     */
    protected function sanitize_log_text(string $text): string
    {
        $username = $this->resolve_env_value('SMTP_USERNAME');
        $password = $this->resolve_env_value('SMTP_PASSWORD', false);

        $secrets = [];
        if ($password !== '') {
            $secrets[] = $password;
            if (strlen($password) >= 4) {
                $secrets[] = base64_encode($password);
            }
        }
        if ($username !== '') {
            $secrets[] = $username;
            if ($password !== '') {
                $secrets[] = base64_encode("\0" . $username . "\0" . $password);
            }
        }

        foreach ($secrets as $secret) {
            $text = str_replace($secret, '[REDACTED]', $text);
        }

        $cleaned = preg_replace('/[\r\n\t]+/', ' ', $text);

        return trim((string) ($cleaned ?? $text));
    }

    /**
     * Write a sanitized line to PHP's error log (isolated for unit testing).
     */
    protected function write_error_log(string $message): void
    {
        error_log($message);
    }

    /**
     * Register read-only admin status page without displaying it in the sidebar menu.
     */
    public function register_admin_menu(): void
    {
        add_submenu_page(
            'options.php',
            'Env SMTP Mailer Status',
            'Env SMTP Mailer',
            'manage_options',
            'env-smtp-mailer',
            [$this, 'render_admin_status_page'],
        );
    }

    /**
     * Add Settings link on Plugins list page.
     *
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public function add_action_links(array $links): array
    {
        $settings_link = '<a href="' . esc_url(admin_url('admin.php?page=env-smtp-mailer')) . '">' . __('Settings', 'env-smtp-mailer') . '</a>';
        array_unshift($links, $settings_link);

        return $links;
    }

    /**
     * Display sanitized instance status badge on wp-admin/plugins.php table row.
     */
    public function render_plugin_row_status($plugin_file, $plugin_data): void
    {
        $is_on = $this->is_instance_on();
        $env_enabled = $this->is_env_enabled();
        $config = $this->get_smtp_config();
        $has_username = $this->resolve_env_value('SMTP_USERNAME') !== '';
        $has_password = $this->resolve_env_value('SMTP_PASSWORD', false) !== '';

        $badge_style = $is_on
            ? 'background:#10b981; color:#fff;'
            : 'background:#f59e0b; color:#fff;';
        $status_text = $is_on ? '● Instance: ON' : '○ Instance: OFF';

        $credentials_label = !$config['auth']
            ? 'Not Required'
            : (($has_username && $has_password) ? 'Set' : 'Missing');

        echo '<tr class="plugin-update-tr"><td colspan="3" class="plugin-update colspanchange"><div class="update-message notice inline notice-alt" style="margin:5px 0 5px 0; border-left-color: ' . ($is_on ? '#10b981' : '#f59e0b') . ';">';
        echo '<p><span style="' . esc_attr($badge_style) . ' padding:3px 8px; border-radius:12px; font-weight:600; font-size:11px; margin-right:8px;">' . esc_html($status_text) . '</span>';
        echo '<strong>SMTP Transport:</strong> <code>SMTP_ENABLED</code> = <code>' . ($env_enabled ? 'true' : 'false') . '</code>';
        echo ' | Host = <code>' . esc_html($config['host'] !== '' ? $config['host'] . ':' . $config['port'] : 'Missing') . '</code>';
        echo ' | Encryption = <code>' . esc_html($config['encryption']) . '</code>';
        echo ' | Credentials = <code>' . esc_html($credentials_label) . '</code>. ';
        if (!$is_on) {
            echo '<span style="color:#d97706;">(Dormant: set <code>SMTP_ENABLED=true</code> and non-empty <code>SMTP_HOST</code> to activate SMTP transport on this instance).</span>';
        }
        echo '</p></div></td></tr>';
    }

    /**
     * Render the read-only admin status page (never rendering raw credentials).
     */
    public function render_admin_status_page(): void
    {
        if (function_exists('current_user_can') && !current_user_can('manage_options')) {
            return;
        }

        $is_on = $this->is_instance_on();
        $env_enabled = $this->is_env_enabled();
        $config = $this->get_smtp_config();
        $has_username = $this->resolve_env_value('SMTP_USERNAME') !== '';
        $has_password = $this->resolve_env_value('SMTP_PASSWORD', false) !== '';
        $smtp_from = $this->resolve_env_value('SMTP_FROM');
        $smtp_from_display = $smtp_from === ''
            ? 'Default (WordPress)'
            : ($this->is_valid_email($smtp_from) ? $smtp_from : 'Invalid (ignored)');
        $smtp_from_name = $this->resolve_env_value('SMTP_FROM_NAME');
        ?>
        <div class="wrap">
            <h1>Env SMTP Mailer Status</h1>

            <div style="background:#fff; border:1px solid #ccd0d4; padding:20px; border-radius:8px; margin-top:20px; max-width:800px;">
                <h2 style="margin-top:0;">Instance Operational Indicator</h2>
                <div style="display:flex; align-items:center; gap:15px; margin-bottom:20px;">
                    <?php if ($is_on) : ?>
                        <span style="background:#10b981; color:#fff; padding:8px 16px; border-radius:20px; font-size:18px; font-weight:bold;">
                            ● Instance Status: ON
                        </span>
                        <span style="color:#10b981; font-weight:600;">Environment-driven SMTP transport for <code>wp_mail()</code> is Active.</span>
                    <?php else : ?>
                        <span style="background:#ef4444; color:#fff; padding:8px 16px; border-radius:20px; font-size:18px; font-weight:bold;">
                            ○ Instance Status: OFF
                        </span>
                        <span style="color:#ef4444; font-weight:600;">Dormant (Zero mail hooks registered; required environment variables missing or OFF).</span>
                    <?php endif; ?>
                </div>

                <table class="widefat fixed striped" style="margin-top:15px;">
                    <thead>
                        <tr>
                            <th>Configuration Setting</th>
                            <th>Effective Value</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>Plugin Enabled (<code>SMTP_ENABLED</code>)</strong></td>
                            <td><code><?php echo $env_enabled ? 'true' : 'false'; ?></code></td>
                            <td>Required (<code>true</code>) to register mail hooks</td>
                        </tr>
                        <tr>
                            <td><strong>SMTP Host (<code>SMTP_HOST</code>)</strong></td>
                            <td><code><?php echo esc_html($config['host'] !== '' ? $config['host'] : 'NOT CONFIGURED'); ?></code></td>
                            <td>Required non-empty SMTP server hostname</td>
                        </tr>
                        <tr>
                            <td><strong>SMTP Port (<code>SMTP_PORT</code>)</strong></td>
                            <td><code><?php echo esc_html((string) $config['port']); ?></code></td>
                            <td>Validated in 1–65535 (defaults: 587 / 465 / 25)</td>
                        </tr>
                        <tr>
                            <td><strong>Encryption (<code>SMTP_ENCRYPTION</code>)</strong></td>
                            <td><code><?php echo esc_html($config['encryption']); ?></code></td>
                            <td><code>tls</code> (STARTTLS), <code>ssl</code> (SMTPS), or <code>none</code></td>
                        </tr>
                        <tr>
                            <td><strong>SMTP Auth (<code>SMTP_AUTH</code>)</strong></td>
                            <td><code><?php echo $config['auth'] ? 'true' : 'false'; ?></code></td>
                            <td>Explicit or inferred from <code>SMTP_USERNAME</code></td>
                        </tr>
                        <tr>
                            <td><strong>Username (<code>SMTP_USERNAME</code>)</strong></td>
                            <td><code><?php echo $has_username ? 'Set' : 'Missing'; ?></code></td>
                            <td>Redacted (never displayed)</td>
                        </tr>
                        <tr>
                            <td><strong>Password (<code>SMTP_PASSWORD</code>)</strong></td>
                            <td><code><?php echo $has_password ? 'Set' : 'Missing'; ?></code></td>
                            <td>Redacted (never displayed)</td>
                        </tr>
                        <tr>
                            <td><strong>From Email (<code>SMTP_FROM</code>)</strong></td>
                            <td><code><?php echo esc_html($smtp_from_display); ?></code></td>
                            <td>Optional validated override for <code>wp_mail_from</code></td>
                        </tr>
                        <tr>
                            <td><strong>From Name (<code>SMTP_FROM_NAME</code>)</strong></td>
                            <td><code><?php echo esc_html($smtp_from_name !== '' ? $smtp_from_name : 'Default (WordPress)'); ?></code></td>
                            <td>Optional override for <code>wp_mail_from_name</code></td>
                        </tr>
                        <tr>
                            <td><strong>EHLO Hostname (<code>SMTP_HOSTNAME</code>)</strong></td>
                            <td><code><?php echo esc_html($config['hostname'] !== '' ? $config['hostname'] : 'Default (Auto)'); ?></code></td>
                            <td>Optional FQDN sent during SMTP EHLO/HELO</td>
                        </tr>
                        <tr>
                            <td><strong>Timeout (<code>SMTP_TIMEOUT</code>)</strong></td>
                            <td><code><?php echo esc_html($config['timeout'] . 's'); ?></code></td>
                            <td>Clamped to 1–120 seconds (default: 15s)</td>
                        </tr>
                    </tbody>
                </table>

                <div style="margin-top:20px; padding:12px; background:#f9fafb; border-left:4px solid #3b82f6;">
                    <h4 style="margin:0 0 5px 0;">Stateless Configuration</h4>
                    <p style="margin:0;">All settings are read from PHP constants or environment variables; nothing is stored in the WordPress database. Credentials are never printed on this screen or written to error logs.</p>
                </div>
            </div>
        </div>
        <?php
    }
}
