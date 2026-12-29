<?php

declare(strict_types=1);

namespace EnvSmtpMailer\TestsSapi;

use PHPUnit\Framework\TestCase;

class SapiTest extends TestCase
{
    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private function request(string $path, string $method = 'GET'): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'ignore_errors' => true,
                'timeout' => 10,
            ],
        ]);
        $body = file_get_contents(getenv('SAPI_BASE_URL') . $path, false, $ctx);
        $headers = $http_response_header ?? [];
        preg_match('/HTTP\/\S+\s+(\d{3})/', $headers[0] ?? '', $m);

        return [(int) ($m[1] ?? 0), implode("\n", $headers), (string) $body];
    }

    public function test_dormant_mode_registers_zero_mail_hooks_over_nginx_and_php_fpm(): void
    {
        [$status, $headers, $body] = $this->request('/?scenario=dormant');

        $this->assertSame(200, $status, $body);
        $this->assertStringContainsString('X-PHP-SAPI: fpm-fcgi', $headers);

        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('fpm-fcgi', $data['sapi']);
        $this->assertSame(0, $data['phpmailer_init_hooks']);
        $this->assertSame(0, $data['wp_mail_from_hooks']);
        $this->assertSame(0, $data['wp_mail_from_name_hooks']);
        $this->assertSame(0, $data['wp_mail_failed_hooks']);
    }

    public function test_admin_status_renders_redacted_diagnostics_over_nginx_and_php_fpm(): void
    {
        [$status, $headers, $body] = $this->request('/?scenario=admin_status');

        $this->assertSame(200, $status, $body);
        $this->assertStringContainsString('X-PHP-SAPI: fpm-fcgi', $headers);
        $this->assertStringContainsString('● Instance: ON', $body);
        $this->assertStringContainsString('● Instance Status: ON', $body);
        $this->assertStringContainsString('smtp.example.test', $body);
        $this->assertStringContainsString('<code>Set</code>', $body);
        $this->assertStringNotContainsString('sapi-secret-user@example.test', $body);
        $this->assertStringNotContainsString('sapi-ultra-secret-password', $body);
    }

    public function test_active_mode_executes_real_phpmailer_smtp_handshake_against_loopback_server(): void
    {
        $tmpDir = sys_get_temp_dir() . '/env-smtp-sapi-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $portFile = $tmpDir . '/port.txt';
        $transcriptFile = $tmpDir . '/transcript.json';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $serverProc = proc_open(
            [PHP_BINARY, __DIR__ . '/mock-smtp-server.php', $portFile, $transcriptFile],
            $descriptors,
            $pipes
        );
        $this->assertIsResource($serverProc, 'Failed to launch loopback mock SMTP server.');
        fclose($pipes[0]);

        try {
            $port = 0;
            for ($i = 0; $i < 50; $i++) {
                if (is_file($portFile)) {
                    $rawPort = trim((string) file_get_contents($portFile));
                    if ($rawPort !== '' && ctype_digit($rawPort)) {
                        $port = (int) $rawPort;
                        break;
                    }
                }
                usleep(50_000);
            }
            $this->assertGreaterThan(0, $port, 'Mock SMTP server did not publish a listening port.');

            [$status, $headers, $body] = $this->request('/?scenario=active_send&smtp_port=' . $port);

            $this->assertSame(200, $status, $body);
            $this->assertStringContainsString('X-PHP-SAPI: fpm-fcgi', $headers);

            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($response['sent']);
            $this->assertSame('smtp', $response['mailer']);
            $this->assertSame('127.0.0.1', $response['host']);
            $this->assertSame($port, $response['port']);
            $this->assertSame('', $response['smtp_secure']);
            $this->assertFalse($response['smtp_auto_tls']);
            $this->assertTrue($response['smtp_auth']);
            $this->assertSame('mail-client.example.test', $response['hostname']);
            $this->assertSame('noreply@example.test', $response['from']);
            $this->assertSame('SAPI Mailer', $response['from_name']);

            // Wait briefly for the mock SMTP process to finish flushing the transcript.
            for ($i = 0; $i < 50; $i++) {
                if (is_file($transcriptFile)) {
                    break;
                }
                usleep(50_000);
            }

            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($serverProc);
            $serverProc = null;

            $this->assertSame(0, $exitCode, 'Mock SMTP server exited non-zero: ' . $stderr);
            $this->assertFileExists($transcriptFile);

            $transcript = json_decode((string) file_get_contents($transcriptFile), true, 512, JSON_THROW_ON_ERROR);
            $commands = $transcript['commands'] ?? [];

            $this->assertContains('EHLO mail-client.example.test', $commands);
            $this->assertTrue(
                in_array('AUTH LOGIN', $commands, true)
                || count(array_filter($commands, static fn (string $c): bool => str_starts_with($c, 'AUTH PLAIN'))) > 0,
                'Expected AUTH command in SMTP transcript: ' . json_encode($commands)
            );
            $this->assertSame('sapi-user@example.test', $transcript['auth']['username'] ?? null);
            $this->assertSame('sapi-secret-pass', $transcript['auth']['password'] ?? null);
            $this->assertContains('MAIL FROM:<noreply@example.test>', $commands);
            $this->assertContains('RCPT TO:<recipient@example.test>', $commands);
            $this->assertContains('DATA', $commands);
            $this->assertContains('QUIT', $commands);

            $rawData = (string) ($transcript['data'] ?? '');
            $this->assertStringContainsString('From: SAPI Mailer <noreply@example.test>', $rawData);
            $this->assertStringContainsString('Subject: Env SMTP Mailer SAPI Test', $rawData);
            $this->assertStringContainsString('Hello from Nginx + PHP-FPM SAPI test.', $rawData);
        } finally {
            if (is_resource($serverProc)) {
                proc_terminate($serverProc);
                @fclose($pipes[1]);
                @fclose($pipes[2]);
                proc_close($serverProc);
            }
            @unlink($portFile);
            @unlink($transcriptFile);
            @rmdir($tmpDir);
        }
    }
}
