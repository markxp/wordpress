<?php

declare(strict_types=1);

namespace EnvSmtpMailer\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EnvSmtpMailer\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use WP_Error;

class PluginTest extends TestCase
{
    /** @var list<string> */
    private const array SMTP_KEYS = [
        'SMTP_ENABLED',
        'SMTP_HOST',
        'SMTP_PORT',
        'SMTP_ENCRYPTION',
        'SMTP_AUTH',
        'SMTP_USERNAME',
        'SMTP_PASSWORD',
        'SMTP_FROM',
        'SMTP_FROM_NAME',
        'SMTP_HOSTNAME',
        'SMTP_TIMEOUT',
    ];

    /** @var callable(string): (string|false) */
    private $emailValidator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSmtpEnv();
        $this->emailValidator = static fn (string $email): string|false => filter_var($email, FILTER_VALIDATE_EMAIL) ?: false;
        Functions\when('is_email')->alias(fn (string $email): string|false => ($this->emailValidator)($email));
    }

    protected function tearDown(): void
    {
        $this->clearSmtpEnv();
        parent::tearDown();
    }

    private function clearSmtpEnv(): void
    {
        foreach (self::SMTP_KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    /**
     * @param array<string, string> $vars
     */
    private function setSmtpEnv(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $_ENV[$key] = $value;
        }
    }

    private function createFakePhpMailer(): object
    {
        return new class () {
            public bool $isSmtpCalled = false;
            public string $Host = '';
            public int $Port = 25;
            public string $SMTPSecure = '';
            public bool $SMTPAutoTLS = true;
            public bool $SMTPAuth = false;
            public ?string $Username = null;
            public ?string $Password = null;
            public int $Timeout = 300;
            public string $Hostname = '';

            public function isSMTP(): void
            {
                $this->isSmtpCalled = true;
            }
        };
    }

    public function test_dormant_when_smtp_enabled_is_unset_or_false(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'false',
            'SMTP_HOST' => 'smtp.example.com',
        ]);

        Actions\expectAdded('phpmailer_init')->never();
        Filters\expectAdded('wp_mail_from')->never();
        Filters\expectAdded('wp_mail_from_name')->never();
        Actions\expectAdded('wp_mail_failed')->never();

        $plugin = new Plugin();

        $this->assertFalse($plugin->is_env_enabled());
        $this->assertTrue($plugin->is_host_configured());
        $this->assertFalse($plugin->is_instance_on());
    }

    public function test_dormant_when_smtp_host_is_missing(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => '   ',
        ]);

        Actions\expectAdded('phpmailer_init')->never();
        Filters\expectAdded('wp_mail_from')->never();
        Filters\expectAdded('wp_mail_from_name')->never();
        Actions\expectAdded('wp_mail_failed')->never();

        $plugin = new Plugin();

        $this->assertTrue($plugin->is_env_enabled());
        $this->assertFalse($plugin->is_host_configured());
        $this->assertFalse($plugin->is_instance_on());
    }

    public function test_registers_mail_hooks_when_instance_is_on(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
        ]);

        Actions\expectAdded('phpmailer_init')->once();
        Filters\expectAdded('wp_mail_from')->once();
        Filters\expectAdded('wp_mail_from_name')->once();
        Actions\expectAdded('wp_mail_failed')->once();

        $plugin = new Plugin();

        $this->assertTrue($plugin->is_instance_on());
    }

    public function test_registers_admin_hooks_in_admin_context_even_when_dormant(): void
    {
        Functions\when('is_admin')->justReturn(true);
        Functions\when('plugin_basename')->justReturn('env-smtp-mailer/env-smtp-mailer.php');

        Actions\expectAdded('admin_menu')->once();
        Filters\expectAdded('plugin_action_links_env-smtp-mailer/env-smtp-mailer.php')->once();
        Actions\expectAdded('after_plugin_row_env-smtp-mailer/env-smtp-mailer.php')->once();
        Actions\expectAdded('phpmailer_init')->never();

        $plugin = new Plugin();

        $this->assertFalse($plugin->is_instance_on());
    }

    public function test_resolves_env_precedence_from_env_to_server_to_getenv(): void
    {
        putenv('SMTP_HOST=getenv.example.com');
        $_SERVER['SMTP_HOST'] = 'server.example.com';

        $plugin = new Plugin();
        $this->assertSame('server.example.com', $plugin->get_smtp_config()['host']);

        $_ENV['SMTP_HOST'] = 'env.example.com';
        $this->assertSame('env.example.com', $plugin->get_smtp_config()['host']);

        unset($_ENV['SMTP_HOST'], $_SERVER['SMTP_HOST']);
        $this->assertSame('getenv.example.com', $plugin->get_smtp_config()['host']);
    }

    public function test_php_constants_override_superglobals_in_isolated_subprocess(): void
    {
        $pluginFile = dirname(__DIR__) . '/src/Plugin.php';
        $runner = <<<'PHP'
            define('ABSPATH', __DIR__ . '/');
            define('SMTP_ENABLED', true);
            define('SMTP_HOST', 'const-smtp.example.com');
            define('SMTP_PORT', 2525);
            define('SMTP_AUTH', false);
            $_ENV['SMTP_ENABLED'] = 'false';
            $_ENV['SMTP_HOST'] = 'env-smtp.example.com';
            $_ENV['SMTP_PORT'] = '587';
            $_ENV['SMTP_AUTH'] = 'true';
            function is_admin(): bool { return false; }
            function add_action(): void {}
            function add_filter(): void {}
            require $argv[1];
            $plugin = new \EnvSmtpMailer\Plugin();
            echo json_encode([
                'on' => $plugin->is_instance_on(),
                'config' => $plugin->get_smtp_config(),
            ], JSON_THROW_ON_ERROR);
            PHP;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-r', $runner, $pluginFile], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(0, $exitCode, $stderr);
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($decoded['on']);
        $this->assertSame('const-smtp.example.com', $decoded['config']['host']);
        $this->assertSame(2525, $decoded['config']['port']);
        $this->assertFalse($decoded['config']['auth']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool, 4: int}>
     */
    public static function encryptionModeProvider(): array
    {
        return [
            'default empty' => ['', 'tls', 'tls', true, 587],
            'tls' => ['tls', 'tls', 'tls', true, 587],
            'starttls uppercase' => ['STARTTLS', 'tls', 'tls', true, 587],
            'ssl' => ['ssl', 'ssl', 'ssl', false, 465],
            'smtps' => ['smtps', 'ssl', 'ssl', false, 465],
            'none' => ['none', 'none', '', false, 25],
            'off' => ['OFF', 'none', '', false, 25],
            'unknown falls back to tls' => ['invalid-mode', 'tls', 'tls', true, 587],
        ];
    }

    #[DataProvider('encryptionModeProvider')]
    public function test_encryption_and_default_port_combinations(
        string $rawMode,
        string $expectedEncryption,
        string $expectedSecure,
        bool $expectedAutoTls,
        int $expectedPort
    ): void {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_ENCRYPTION' => $rawMode,
        ]);

        $plugin = new Plugin();
        $mailer = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer);

        $this->assertTrue($mailer->isSmtpCalled);
        $this->assertSame('smtp.example.com', $mailer->Host);
        $this->assertSame($expectedSecure, $mailer->SMTPSecure);
        $this->assertSame($expectedAutoTls, $mailer->SMTPAutoTLS);
        $this->assertSame($expectedPort, $mailer->Port);
        $this->assertSame($expectedEncryption, $plugin->get_smtp_config()['encryption']);
    }

    public function test_explicit_port_validation_and_guardrails(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_ENCRYPTION' => 'tls',
            'SMTP_PORT' => '2525',
        ]);
        $plugin = new Plugin();
        $this->assertSame(2525, $plugin->get_smtp_config()['port']);

        foreach (['1' => 1, '65535' => 65535] as $validPort => $expected) {
            $_ENV['SMTP_PORT'] = (string) $validPort;
            $this->assertSame($expected, $plugin->get_smtp_config()['port']);
        }

        foreach (['0', '-5', '65536', '99999', '587.5', 'not-a-port'] as $invalidPort) {
            $_ENV['SMTP_PORT'] = $invalidPort;
            $this->assertSame(587, $plugin->get_smtp_config()['port'], "Invalid port {$invalidPort} should fall back to 587.");
        }
    }

    public function test_auth_inference_vs_explicit_smtp_auth_and_credential_assignment(): void
    {
        // 1. No SMTP_AUTH and no SMTP_USERNAME -> auth false, credentials untouched
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_PASSWORD' => 'orphan-pass',
        ]);
        $plugin = new Plugin();
        $mailer = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer);

        $this->assertFalse($mailer->SMTPAuth);
        $this->assertNull($mailer->Username);
        $this->assertNull($mailer->Password);

        // 2. No SMTP_AUTH + non-empty SMTP_USERNAME -> inferred true, preserves spaces in password
        $_ENV['SMTP_USERNAME'] = 'mailer@example.com';
        $_ENV['SMTP_PASSWORD'] = '  spaced-secret  ';
        $mailer2 = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer2);

        $this->assertTrue($mailer2->SMTPAuth);
        $this->assertSame('mailer@example.com', $mailer2->Username);
        $this->assertSame('  spaced-secret  ', $mailer2->Password);

        // 3. Explicit SMTP_AUTH=false overrides non-empty SMTP_USERNAME
        $_ENV['SMTP_AUTH'] = 'false';
        $mailer3 = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer3);

        $this->assertFalse($mailer3->SMTPAuth);
        $this->assertNull($mailer3->Username);
        $this->assertNull($mailer3->Password);

        // 4. Explicit SMTP_AUTH=true with credentials
        $_ENV['SMTP_AUTH'] = 'true';
        $mailer4 = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer4);

        $this->assertTrue($mailer4->SMTPAuth);
        $this->assertSame('mailer@example.com', $mailer4->Username);
        $this->assertSame('  spaced-secret  ', $mailer4->Password);

        // 5. Whitespace-only SMTP_USERNAME does not infer auth=true
        unset($_ENV['SMTP_AUTH']);
        $_ENV['SMTP_USERNAME'] = '   ';
        $this->assertFalse($plugin->resolve_auth());

        // 6. Numeric/word boolean strings for SMTP_AUTH and SMTP_ENABLED
        $_ENV['SMTP_AUTH'] = '1';
        $this->assertTrue($plugin->resolve_auth());
        $_ENV['SMTP_AUTH'] = '0';
        $this->assertFalse($plugin->resolve_auth());
        $_ENV['SMTP_ENABLED'] = '1';
        $this->assertTrue($plugin->is_env_enabled());
        $_ENV['SMTP_ENABLED'] = '0';
        $this->assertFalse($plugin->is_env_enabled());
    }

    public function test_timeout_clamping_and_optional_hostname(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
        ]);
        $plugin = new Plugin();

        $mailer = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer);
        $this->assertSame(15, $mailer->Timeout);
        $this->assertSame('', $mailer->Hostname);

        $_ENV['SMTP_TIMEOUT'] = '0';
        $this->assertSame(1, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '-10';
        $this->assertSame(1, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '999';
        $this->assertSame(120, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '1';
        $this->assertSame(1, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '120';
        $this->assertSame(120, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '121';
        $this->assertSame(120, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '15.5';
        $this->assertSame(15, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = 'abc';
        $this->assertSame(15, $plugin->resolve_timeout());

        $_ENV['SMTP_TIMEOUT'] = '30';
        $_ENV['SMTP_HOSTNAME'] = 'www.example.com';
        $mailer2 = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer2);
        $this->assertSame(30, $mailer2->Timeout);
        $this->assertSame('www.example.com', $mailer2->Hostname);
    }

    public function test_sender_filters_validate_email_and_apply_name(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_FROM' => 'noreply@example.com',
            'SMTP_FROM_NAME' => 'Example Mailer',
        ]);

        $plugin = new Plugin();

        $this->assertSame('noreply@example.com', $plugin->filter_mail_from('wordpress@localhost'));
        $this->assertSame('Example Mailer', $plugin->filter_mail_from_name('WordPress'));

        $_ENV['SMTP_FROM'] = 'not-a-valid-email';
        $this->assertSame('wordpress@localhost', $plugin->filter_mail_from('wordpress@localhost'));

        $_ENV['SMTP_FROM_NAME'] = "Example\r\nBcc: evil@example.com";
        $this->assertSame('Example Bcc: evil@example.com', $plugin->filter_mail_from_name('WordPress'));

        unset($_ENV['SMTP_FROM'], $_ENV['SMTP_FROM_NAME']);
        $this->assertSame('wordpress@localhost', $plugin->filter_mail_from('wordpress@localhost'));
        $this->assertSame('WordPress', $plugin->filter_mail_from_name('WordPress'));
    }

    public function test_sender_filter_uses_wordpress_is_email_when_available(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_FROM' => 'custom@example.com',
        ]);

        $calledWith = [];
        $this->emailValidator = static function (string $email) use (&$calledWith): false {
            $calledWith[] = $email;

            return false;
        };

        $plugin = new Plugin();
        $this->assertSame('fallback@example.com', $plugin->filter_mail_from('fallback@example.com'));
        $this->assertSame(['custom@example.com'], $calledWith);
    }

    public function test_sender_filter_falls_back_to_filter_var_when_is_email_is_unavailable(): void
    {
        $pluginFile = dirname(__DIR__) . '/src/Plugin.php';
        $runner = <<<'PHP'
            define('ABSPATH', __DIR__ . '/');
            $_ENV['SMTP_ENABLED'] = 'true';
            $_ENV['SMTP_HOST'] = 'smtp.example.com';
            $_ENV['SMTP_FROM'] = 'valid@example.com';
            function is_admin(): bool { return false; }
            function add_action(): void {}
            function add_filter(): void {}
            require $argv[1];
            $plugin = new \EnvSmtpMailer\Plugin();
            $valid = $plugin->filter_mail_from('fallback@example.com');
            $_ENV['SMTP_FROM'] = 'invalid-email';
            $invalid = $plugin->filter_mail_from('fallback@example.com');
            echo json_encode([
                'has_is_email' => function_exists('is_email'),
                'valid' => $valid,
                'invalid' => $invalid,
            ], JSON_THROW_ON_ERROR);
            PHP;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-r', $runner, $pluginFile], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(0, $exitCode, $stderr);
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($decoded['has_is_email']);
        $this->assertSame('valid@example.com', $decoded['valid']);
        $this->assertSame('fallback@example.com', $decoded['invalid']);
    }

    public function test_wp_mail_failed_logs_sanitized_summary_without_leaking_secrets_or_body(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_USERNAME' => 'secret-user@example.com',
            'SMTP_PASSWORD' => 'top-secret-password-999',
        ]);

        $captured = [];
        $plugin = \Mockery::mock(Plugin::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $plugin->shouldReceive('write_error_log')
            ->andReturnUsing(function (string $message) use (&$captured): void {
                $captured[] = $message;
            });

        $error = new WP_Error(
            'wp_mail_failed',
            "SMTP Error: Could not authenticate user secret-user@example.com with pass top-secret-password-999\r\nNext line",
            [
                'to' => ['alice@example.com', 'bob@example.com'],
                'subject' => 'Confidential Reset Link',
                'message' => 'Super sensitive email body content',
            ]
        );

        $plugin->log_mail_failure($error);

        $this->assertCount(1, $captured);
        $logLine = $captured[0];
        $this->assertStringContainsString('[env-smtp-mailer] wp_mail failed (code=wp_mail_failed, recipients=2):', $logLine);
        $this->assertStringContainsString('[REDACTED]', $logLine);
        $this->assertStringNotContainsString('secret-user@example.com', $logLine);
        $this->assertStringNotContainsString('top-secret-password-999', $logLine);
        $this->assertStringNotContainsString('alice@example.com', $logLine);
        $this->assertStringNotContainsString('Confidential Reset Link', $logLine);
        $this->assertStringNotContainsString('Super sensitive email body content', $logLine);
        $this->assertStringNotContainsString("\n", $logLine);
        $this->assertStringNotContainsString("\r", $logLine);

        // Also handles comma-separated string 'to', base64-encoded auth echoes, empty error fields, and non-objects.
        $plugin->log_mail_failure(new WP_Error('smtp_timeout', 'Timed out', ['to' => 'a@example.com, b@example.com, c@example.com']));
        $this->assertCount(2, $captured);
        $this->assertStringContainsString('recipients=3', $captured[1]);

        $b64Pass = base64_encode('top-secret-password-999');
        $b64Plain = base64_encode("\0secret-user@example.com\0top-secret-password-999");
        $plugin->log_mail_failure(new WP_Error('', "535 rejected {$b64Pass} and {$b64Plain}", []));
        $this->assertCount(3, $captured);
        $this->assertStringContainsString('code=unknown, recipients=0', $captured[2]);
        $this->assertStringNotContainsString($b64Pass, $captured[2]);
        $this->assertStringNotContainsString($b64Plain, $captured[2]);

        $plugin->log_mail_failure('not-an-error');
        $this->assertCount(3, $captured);
    }

    public function test_extensible_config_filter_and_phpmailer_init_action(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_USERNAME' => 'secret-user@example.com',
            'SMTP_PASSWORD' => 'secret-pass',
        ]);

        $receivedConfig = null;
        Filters\expectApplied('env_smtp_mailer_config')
            ->once()
            ->andReturnUsing(function (array $config) use (&$receivedConfig): array {
                $receivedConfig = $config;
                $config['host'] = 'override.example.com';
                $config['encryption'] = 'ssl';
                $config['timeout'] = 45;

                return $config;
            });

        $actionMailer = null;
        Actions\expectDone('env_smtp_mailer_phpmailer_init')
            ->once()
            ->whenHappen(function (object $phpmailer) use (&$actionMailer): void {
                $actionMailer = $phpmailer;
            });

        $plugin = new Plugin();
        $mailer = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer);

        $this->assertIsArray($receivedConfig);
        $this->assertArrayNotHasKey('username', $receivedConfig);
        $this->assertArrayNotHasKey('password', $receivedConfig);

        $this->assertSame('override.example.com', $mailer->Host);
        $this->assertSame('ssl', $mailer->SMTPSecure);
        $this->assertFalse($mailer->SMTPAutoTLS);
        $this->assertSame(465, $mailer->Port);
        $this->assertSame(45, $mailer->Timeout);
        $this->assertSame($mailer, $actionMailer);
    }

    public function test_config_filter_guardrails_preserve_explicit_port_and_handle_invalid_values(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_PORT' => '2525',
            'SMTP_ENCRYPTION' => 'tls',
        ]);

        // 1. Changing encryption from tls -> none via filter re-derives smtp_auto_tls=false while preserving explicit SMTP_PORT=2525
        Filters\expectApplied('env_smtp_mailer_config')
            ->once()
            ->andReturnUsing(static function (array $config): array {
                $config['host'] = "   \r\n ";
                $config['encryption'] = 'none';

                return $config;
            });

        $plugin = new Plugin();
        $mailer = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer);

        $this->assertSame('smtp.example.com', $mailer->Host);
        $this->assertSame(2525, $mailer->Port);
        $this->assertSame('', $mailer->SMTPSecure);
        $this->assertFalse($mailer->SMTPAutoTLS);

        // 2. Changing encryption from ssl -> none while explicitly toggling smtp_auto_tls=true respects the explicit override
        $_ENV['SMTP_ENCRYPTION'] = 'ssl';
        Filters\expectApplied('env_smtp_mailer_config')
            ->once()
            ->andReturnUsing(static function (array $config): array {
                $config['encryption'] = 'none';
                $config['smtp_auto_tls'] = true;

                return $config;
            });

        $mailer2 = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer2);

        $this->assertSame(2525, $mailer2->Port);
        $this->assertSame('', $mailer2->SMTPSecure);
        $this->assertTrue($mailer2->SMTPAutoTLS);

        // 3. Non-array filter return falls back cleanly to defaults
        $_ENV['SMTP_ENCRYPTION'] = 'tls';
        Filters\expectApplied('env_smtp_mailer_config')
            ->once()
            ->andReturn(null);

        $mailer3 = $this->createFakePhpMailer();
        $plugin->configure_phpmailer($mailer3);
        $this->assertSame('smtp.example.com', $mailer3->Host);
        $this->assertSame(2525, $mailer3->Port);
        $this->assertSame('tls', $mailer3->SMTPSecure);
    }

    public function test_admin_ui_menus_row_badge_and_status_page_never_leak_secrets(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'true',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_PORT' => '587',
            'SMTP_ENCRYPTION' => 'tls',
            'SMTP_AUTH' => 'true',
            'SMTP_USERNAME' => 'do-not-leak-user@example.com',
            'SMTP_PASSWORD' => 'do-not-leak-secret-pw',
            'SMTP_FROM' => 'noreply@example.com',
            'SMTP_FROM_NAME' => 'Example Org',
            'SMTP_HOSTNAME' => 'mail.example.com',
            'SMTP_TIMEOUT' => '25',
        ]);

        Functions\expect('add_submenu_page')
            ->once()
            ->with(
                'options.php',
                'Env SMTP Mailer Status',
                'Env SMTP Mailer',
                'manage_options',
                'env-smtp-mailer',
                \Mockery::type('array')
            );
        Functions\when('admin_url')->justReturn('https://example.com/wp/wp-admin/admin.php?page=env-smtp-mailer');
        Functions\when('current_user_can')->justReturn(true);

        $plugin = new Plugin();
        $plugin->register_admin_menu();

        $links = $plugin->add_action_links(['deactivate' => '<a href="#">Deactivate</a>']);
        $this->assertCount(2, $links);
        $this->assertStringContainsString('admin.php?page=env-smtp-mailer', $links[0]);

        ob_start();
        try {
            $plugin->render_plugin_row_status('env-smtp-mailer/env-smtp-mailer.php', []);
        } finally {
            $rowHtml = (string) ob_get_clean();
        }

        $this->assertStringContainsString('● Instance: ON', $rowHtml);
        $this->assertStringContainsString('smtp.example.com:587', $rowHtml);
        $this->assertStringContainsString('Credentials = <code>Set</code>', $rowHtml);
        $this->assertStringNotContainsString('do-not-leak-user@example.com', $rowHtml);
        $this->assertStringNotContainsString('do-not-leak-secret-pw', $rowHtml);

        ob_start();
        try {
            $plugin->render_admin_status_page();
        } finally {
            $pageHtml = (string) ob_get_clean();
        }

        $this->assertStringContainsString('● Instance Status: ON', $pageHtml);
        $this->assertStringContainsString('smtp.example.com', $pageHtml);
        $this->assertStringContainsString('587', $pageHtml);
        $this->assertStringContainsString('noreply@example.com', $pageHtml);
        $this->assertStringContainsString('Example Org', $pageHtml);
        $this->assertStringContainsString('mail.example.com', $pageHtml);
        $this->assertStringContainsString('25s', $pageHtml);
        $this->assertStringContainsString('<code>Set</code>', $pageHtml);
        $this->assertStringNotContainsString('do-not-leak-user@example.com', $pageHtml);
        $this->assertStringNotContainsString('do-not-leak-secret-pw', $pageHtml);
    }

    public function test_admin_ui_renders_off_state_missing_credentials_invalid_from_and_enforces_capability(): void
    {
        $this->setSmtpEnv([
            'SMTP_ENABLED' => 'false',
            'SMTP_AUTH' => 'false',
        ]);

        $plugin = new Plugin();

        ob_start();
        try {
            $plugin->render_plugin_row_status('env-smtp-mailer/env-smtp-mailer.php', []);
        } finally {
            $rowHtml = (string) ob_get_clean();
        }
        $this->assertStringContainsString('○ Instance: OFF', $rowHtml);
        $this->assertStringContainsString('Credentials = <code>Not Required</code>', $rowHtml);

        // Auth enabled with missing password + invalid SMTP_FROM
        $_ENV['SMTP_ENABLED'] = 'true';
        $_ENV['SMTP_HOST'] = 'smtp.example.com';
        $_ENV['SMTP_AUTH'] = 'true';
        $_ENV['SMTP_USERNAME'] = 'only-user@example.com';
        $_ENV['SMTP_FROM'] = 'not-an-email';

        ob_start();
        try {
            $plugin->render_plugin_row_status('env-smtp-mailer/env-smtp-mailer.php', []);
        } finally {
            $missingCredRowHtml = (string) ob_get_clean();
        }
        $this->assertStringContainsString('Credentials = <code>Missing</code>', $missingCredRowHtml);
        $this->assertStringNotContainsString('only-user@example.com', $missingCredRowHtml);

        Functions\expect('current_user_can')
            ->once()
            ->with('manage_options')
            ->andReturn(true);

        ob_start();
        try {
            $plugin->render_admin_status_page();
        } finally {
            $statusHtml = (string) ob_get_clean();
        }
        $this->assertStringContainsString('Invalid (ignored)', $statusHtml);
        $this->assertStringContainsString('<code>Set</code>', $statusHtml);
        $this->assertStringContainsString('<code>Missing</code>', $statusHtml);
        $this->assertStringNotContainsString('only-user@example.com', $statusHtml);

        // Capability denial returns empty output
        Functions\expect('current_user_can')
            ->once()
            ->with('manage_options')
            ->andReturn(false);

        ob_start();
        try {
            $plugin->render_admin_status_page();
        } finally {
            $deniedHtml = (string) ob_get_clean();
        }
        $this->assertSame('', $deniedHtml);
    }
}
