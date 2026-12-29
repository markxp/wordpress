<?php

declare(strict_types=1);

header('X-PHP-SAPI: ' . PHP_SAPI);

if (isset($_GET['sapi_health'])) {
    echo 'ok';
    exit;
}

define('ABSPATH', dirname(__DIR__) . '/');

$GLOBALS['sapi_actions'] = [];
$GLOBALS['sapi_filters'] = [];

function add_action(string $hook, callable $cb, int $priority = 10, int $args = 1): void
{
    $GLOBALS['sapi_actions'][$hook][$priority][] = $cb;
}

function add_filter(string $hook, callable $cb, int $priority = 10, int $args = 1): void
{
    $GLOBALS['sapi_filters'][$hook][$priority][] = $cb;
}

function do_action(string $hook, mixed ...$args): void
{
    foreach ($GLOBALS['sapi_actions'][$hook] ?? [] as $callbacks) {
        foreach ($callbacks as $cb) {
            $cb(...$args);
        }
    }
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    foreach ($GLOBALS['sapi_filters'][$hook] ?? [] as $callbacks) {
        foreach ($callbacks as $cb) {
            $value = $cb($value, ...$args);
        }
    }

    return $value;
}

function is_admin(): bool
{
    return ($_GET['scenario'] ?? '') === 'admin_status';
}

function current_user_can(string $capability): bool
{
    return $capability === 'manage_options';
}

function add_submenu_page(string $parent, string $pageTitle, string $menuTitle, string $capability, string $slug, callable $callback): void
{
    $GLOBALS['sapi_submenu_callback'] = $callback;
}

function admin_url(string $path = ''): string
{
    return 'http://localhost/wp/wp-admin/' . ltrim($path, '/');
}

function plugin_basename(string $file): string
{
    return 'env-smtp-mailer/env-smtp-mailer.php';
}

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_attr(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_url(string $url): string
{
    return $url;
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        /** @var array<string, mixed> */
        private array $data;

        /**
         * @param array<string, mixed>|string $data
         */
        public function __construct(private string $code = '', private string $message = '', array|string $data = '')
        {
            $this->data = is_array($data) ? $data : ['status' => $data];
        }

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_error_data(): array
        {
            return $this->data;
        }
    }
}

$scenario = (string) ($_GET['scenario'] ?? '');

if ($scenario === 'dormant') {
    $_ENV['SMTP_ENABLED'] = 'false';
    $_ENV['SMTP_HOST'] = '127.0.0.1';

    require_once dirname(__DIR__) . '/env-smtp-mailer.php';

    header('Content-Type: application/json');
    echo json_encode([
        'sapi' => PHP_SAPI,
        'phpmailer_init_hooks' => count($GLOBALS['sapi_actions']['phpmailer_init'][10] ?? []),
        'wp_mail_from_hooks' => count($GLOBALS['sapi_filters']['wp_mail_from'][10] ?? []),
        'wp_mail_from_name_hooks' => count($GLOBALS['sapi_filters']['wp_mail_from_name'][10] ?? []),
        'wp_mail_failed_hooks' => count($GLOBALS['sapi_actions']['wp_mail_failed'][10] ?? []),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($scenario === 'admin_status') {
    $_ENV['SMTP_ENABLED'] = 'true';
    $_ENV['SMTP_HOST'] = 'smtp.example.test';
    $_ENV['SMTP_PORT'] = '587';
    $_ENV['SMTP_ENCRYPTION'] = 'tls';
    $_ENV['SMTP_AUTH'] = 'true';
    $_ENV['SMTP_USERNAME'] = 'sapi-secret-user@example.test';
    $_ENV['SMTP_PASSWORD'] = 'sapi-ultra-secret-password';
    $_ENV['SMTP_FROM'] = 'noreply@example.test';

    require_once dirname(__DIR__) . '/env-smtp-mailer.php';

    do_action('admin_menu');
    ob_start();
    do_action('after_plugin_row_env-smtp-mailer/env-smtp-mailer.php', 'env-smtp-mailer/env-smtp-mailer.php', []);
    if (isset($GLOBALS['sapi_submenu_callback']) && is_callable($GLOBALS['sapi_submenu_callback'])) {
        ($GLOBALS['sapi_submenu_callback'])();
    }
    echo (string) ob_get_clean();
    exit;
}

if (in_array($scenario, ['active_send', 'no_auth_send', 'auth_failure'], true)) {
    $smtpPort = (int) ($_GET['smtp_port'] ?? 0);
    if ($smtpPort < 1 || $smtpPort > 65535) {
        http_response_code(400);
        echo 'Missing valid smtp_port';
        exit;
    }

    $phpMailerDir = dirname(__DIR__, 3) . '/web/wp/wp-includes/PHPMailer';
    if (!is_file($phpMailerDir . '/PHPMailer.php')) {
        http_response_code(500);
        echo 'WordPress core PHPMailer not found at ' . $phpMailerDir;
        exit;
    }

    require_once $phpMailerDir . '/Exception.php';
    require_once $phpMailerDir . '/SMTP.php';
    require_once $phpMailerDir . '/PHPMailer.php';

    $_ENV['SMTP_ENABLED'] = 'true';
    $_ENV['SMTP_HOST'] = '127.0.0.1';
    $_ENV['SMTP_PORT'] = (string) $smtpPort;
    $_ENV['SMTP_ENCRYPTION'] = 'none';
    $_ENV['SMTP_FROM'] = 'noreply@example.test';
    $_ENV['SMTP_FROM_NAME'] = 'SAPI Mailer';
    $_ENV['SMTP_HOSTNAME'] = 'mail-client.example.test';
    $_ENV['SMTP_TIMEOUT'] = '5';

    if ($scenario === 'no_auth_send') {
        $_ENV['SMTP_AUTH'] = 'false';
    } else {
        $_ENV['SMTP_AUTH'] = 'true';
        $_ENV['SMTP_USERNAME'] = 'sapi-user@example.test';
        $_ENV['SMTP_PASSWORD'] = 'sapi-secret-pass';
    }

    require_once dirname(__DIR__) . '/env-smtp-mailer.php';

    $phpmailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    $fromEmail = (string) apply_filters('wp_mail_from', 'wordpress@localhost');
    $fromName = (string) apply_filters('wp_mail_from_name', 'WordPress');
    $phpmailer->setFrom($fromEmail, $fromName, false);
    $phpmailer->addAddress('recipient@example.test');
    $phpmailer->Subject = 'Env SMTP Mailer SAPI Test';
    $phpmailer->Body = 'Hello from Nginx + PHP-FPM SAPI test.';

    do_action('phpmailer_init', $phpmailer);

    if ($scenario === 'auth_failure') {
        $errorLogFile = tempnam(sys_get_temp_dir(), 'env-smtp-err-');
        $prevErrorLog = ini_get('error_log');
        if (is_string($errorLogFile)) {
            ini_set('error_log', $errorLogFile);
        }

        $server535 = '';
        $phpmailer->SMTPDebug = 2;
        $phpmailer->Debugoutput = static function (string $str) use (&$server535): void {
            if (str_contains($str, '535 ')) {
                $server535 = trim($str);
            }
        };

        $failed = false;
        try {
            $phpmailer->send();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            $failed = true;
            $detail = trim($e->getMessage() . ' ' . $server535);
            do_action(
                'wp_mail_failed',
                new WP_Error(
                    'wp_mail_failed',
                    $detail,
                    [
                        'to' => ['recipient@example.test', 'second@example.test'],
                        'subject' => 'Secret Subject Line',
                        'message' => 'Sensitive Message Body',
                    ]
                )
            );
        } finally {
            if ($prevErrorLog !== false) {
                ini_set('error_log', (string) $prevErrorLog);
            }
        }

        $logged = is_string($errorLogFile) && is_file($errorLogFile) ? (string) file_get_contents($errorLogFile) : '';
        if (is_string($errorLogFile)) {
            @unlink($errorLogFile);
        }

        header('Content-Type: application/json');
        echo json_encode([
            'sapi' => PHP_SAPI,
            'failed' => $failed,
            'error_log' => $logged,
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    $sent = $phpmailer->send();

    header('Content-Type: application/json');
    echo json_encode([
        'sapi' => PHP_SAPI,
        'sent' => $sent,
        'mailer' => $phpmailer->Mailer,
        'host' => $phpmailer->Host,
        'port' => $phpmailer->Port,
        'smtp_secure' => $phpmailer->SMTPSecure,
        'smtp_auto_tls' => $phpmailer->SMTPAutoTLS,
        'smtp_auth' => $phpmailer->SMTPAuth,
        'hostname' => $phpmailer->Hostname,
        'from' => $phpmailer->From,
        'from_name' => $phpmailer->FromName,
    ], JSON_THROW_ON_ERROR);
    exit;
}

http_response_code(404);
echo 'Unknown scenario';
