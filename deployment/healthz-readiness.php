<?php

declare(strict_types=1);

/**
 * Standalone PHP-FPM readiness probe endpoint (`/usr/local/share/health/healthz-readiness.php`).
 *
 * Executed exclusively by Nginx on the internal health port (`:8081/healthz-readiness`)
 * against the isolated PHP-FPM `[health]` pool (`127.0.0.1:9002`), never placed under `web/`
 * and never bootstrapping WordPress (`wp-load.php`) or the root Composer autoloader.
 */

use Health\CheckInterface;
use Health\CheckResult;
use Health\Checks\CgroupCpuCheck;
use Health\Checks\CgroupMemoryCheck;
use Health\Checks\OpcacheCheck;
use Health\Checks\PhpMemoryLimitCheck;
use Health\Checks\TempStorageCheck;
use Health\HealthEvaluator;
use Health\InvalidCheckConfigException;

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Content-Type: application/json');

$envString = static function (string $name): ?string {
    $value = getenv($name);
    if ($value === false) {
        return null;
    }

    $trimmed = trim($value);

    return $trimmed === '' ? null : $trimmed;
};

$envInt = static function (string $name) use ($envString): ?int {
    $raw = $envString($name);
    if ($raw === null) {
        return null;
    }

    if (preg_match('/^-?\d+\z/', $raw) !== 1) {
        throw new InvalidCheckConfigException(
            sprintf('Environment variable %s must be an integer, got "%s".', $name, $raw),
        );
    }

    $parsed = filter_var($raw, FILTER_VALIDATE_INT);
    if (!is_int($parsed)) {
        throw new InvalidCheckConfigException(
            sprintf('Environment variable %s is out of integer range: "%s".', $name, $raw),
        );
    }

    return $parsed;
};

$envFloat = static function (string $name) use ($envString): ?float {
    $raw = $envString($name);
    if ($raw === null) {
        return null;
    }

    if (!is_numeric($raw)) {
        throw new InvalidCheckConfigException(
            sprintf('Environment variable %s must be a finite number, got "%s".', $name, $raw),
        );
    }

    $parsed = (float) $raw;
    if (!is_finite($parsed)) {
        throw new InvalidCheckConfigException(
            sprintf('Environment variable %s must be a finite number, got "%s".', $name, $raw),
        );
    }

    return $parsed;
};

$envBool = static function (string $name) use ($envString): ?bool {
    $raw = $envString($name);
    if ($raw === null) {
        return null;
    }

    $parsed = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    if (!is_bool($parsed)) {
        throw new InvalidCheckConfigException(
            sprintf('Environment variable %s must be a boolean, got "%s".', $name, $raw),
        );
    }

    return $parsed;
};

try {
    $autoloadPath = $envString('HEALTH_AUTOLOAD_PATH') ?? '/var/www/html/health/vendor/autoload.php';
    if (!is_file($autoloadPath) || !is_readable($autoloadPath)) {
        throw new RuntimeException(
            sprintf('Health check autoloader not found or unreadable at "%s".', $autoloadPath),
        );
    }

    require_once $autoloadPath;

    $fpmListen = $envString('PM_STATUS_LISTEN') ?? '127.0.0.1:9001';
    $fpmStatusPath = $envString('PM_STATUS_PATH') ?? '/status';
    $fpmMaxActiveRatio = $envFloat('HEALTHZ_FPM_MAX_ACTIVE_RATIO') ?? 0.90;
    $fpmMaxListenQueue = $envInt('HEALTHZ_FPM_MAX_LISTEN_QUEUE') ?? 0;

    $fpmPoolCheck = new class ($fpmListen, $fpmStatusPath, $fpmMaxActiveRatio, $fpmMaxListenQueue) implements CheckInterface {
        private const NAME = 'php_fpm_pool';

        private readonly string $listen;

        private readonly string $statusPath;

        private readonly float $maxActiveRatio;

        private readonly int $maxListenQueue;

        public function __construct(
            string $listen,
            string $statusPath,
            float $maxActiveRatio,
            int $maxListenQueue,
        ) {
            if ($listen === '') {
                throw new InvalidCheckConfigException('PM_STATUS_LISTEN must not be empty.');
            }

            if ($statusPath === '' || !str_starts_with($statusPath, '/')) {
                throw new InvalidCheckConfigException('PM_STATUS_PATH must be a non-empty path starting with "/".');
            }

            if (!is_finite($maxActiveRatio) || $maxActiveRatio <= 0.0 || $maxActiveRatio > 1.0) {
                throw new InvalidCheckConfigException('HEALTHZ_FPM_MAX_ACTIVE_RATIO must be in (0.0, 1.0].');
            }

            if ($maxListenQueue < 0) {
                throw new InvalidCheckConfigException('HEALTHZ_FPM_MAX_LISTEN_QUEUE must be >= 0.');
            }

            $this->listen = $listen;
            $this->statusPath = $statusPath;
            $this->maxActiveRatio = $maxActiveRatio;
            $this->maxListenQueue = $maxListenQueue;
        }

        public function check(): CheckResult
        {
            $uri = $this->resolveSocketUri();
            $errno = 0;
            $errstr = '';

            $fp = @stream_socket_client($uri, $errno, $errstr, 2.0);
            if ($fp === false) {
                return CheckResult::unhealthy(
                    self::NAME,
                    sprintf('PHP-FPM status connection failed (%s): [%d] %s', $uri, $errno, $errstr),
                    ['listen' => $this->listen],
                );
            }

            stream_set_timeout($fp, 2);

            $packet = $this->buildFastCgiRequest();
            $written = @fwrite($fp, $packet);
            if ($written !== strlen($packet)) {
                fclose($fp);

                return CheckResult::unhealthy(
                    self::NAME,
                    sprintf('Failed to write FastCGI status packet to %s.', $uri),
                    ['listen' => $this->listen],
                );
            }

            $stdout = '';
            $timedOut = false;

            while (!feof($fp)) {
                $header = $this->readExact($fp, 8, $timedOut);
                if ($header === null) {
                    break;
                }

                /** @var array{ver:int,type:int,req:int,len:int,pad:int,res:int}|false $hdr */
                $hdr = unpack('Cver/Ctype/nreq/nlen/Cpad/Cres', $header);
                if ($hdr === false) {
                    fclose($fp);

                    return CheckResult::unhealthy(
                        self::NAME,
                        'Malformed FastCGI record header from PHP-FPM status endpoint.',
                        ['listen' => $this->listen],
                    );
                }

                $body = '';
                if ($hdr['len'] > 0) {
                    $chunk = $this->readExact($fp, $hdr['len'], $timedOut);
                    if ($chunk === null) {
                        break;
                    }
                    $body = $chunk;
                }

                if ($hdr['pad'] > 0) {
                    $pad = $this->readExact($fp, $hdr['pad'], $timedOut);
                    if ($pad === null) {
                        break;
                    }
                }

                if ($hdr['type'] === 6) { // FCGI_STDOUT
                    $stdout .= $body;
                } elseif ($hdr['type'] === 3) { // FCGI_END_REQUEST
                    break;
                }
            }

            $meta = stream_get_meta_data($fp);
            fclose($fp);

            if ($timedOut || $meta['timed_out']) {
                return CheckResult::unhealthy(
                    self::NAME,
                    sprintf('Timed out reading FastCGI status response from %s.', $uri),
                    ['listen' => $this->listen],
                );
            }

            $bodyStart = strpos($stdout, "\r\n\r\n");
            $separatorLen = 4;
            if ($bodyStart === false) {
                $bodyStart = strpos($stdout, "\n\n");
                $separatorLen = 2;
            }

            if ($bodyStart === false) {
                return CheckResult::unhealthy(
                    self::NAME,
                    'Invalid PHP-FPM status response: missing CGI header/body separator.',
                    ['listen' => $this->listen],
                );
            }

            $jsonBody = substr($stdout, $bodyStart + $separatorLen);
            $decoded = json_decode($jsonBody, true);
            if (
                !is_array($decoded)
                || !isset($decoded['active processes'], $decoded['total processes'], $decoded['listen queue'])
                || !is_numeric($decoded['active processes'])
                || !is_numeric($decoded['total processes'])
                || !is_numeric($decoded['listen queue'])
            ) {
                return CheckResult::unhealthy(
                    self::NAME,
                    'Invalid PHP-FPM JSON status payload.',
                    ['listen' => $this->listen],
                );
            }

            $activeProcesses = (int) $decoded['active processes'];
            $totalProcesses = (int) $decoded['total processes'];
            $listenQueue = (int) $decoded['listen queue'];

            if ($totalProcesses <= 0) {
                return CheckResult::unhealthy(
                    self::NAME,
                    sprintf('PHP-FPM reported non-positive total processes (%d).', $totalProcesses),
                    [
                        'active_processes' => $activeProcesses,
                        'total_processes' => $totalProcesses,
                        'listen_queue' => $listenQueue,
                    ],
                );
            }

            $activeRatio = $activeProcesses / $totalProcesses;
            $metrics = [
                'active_processes' => $activeProcesses,
                'total_processes' => $totalProcesses,
                'active_ratio' => round($activeRatio, 4),
                'max_active_ratio' => $this->maxActiveRatio,
                'listen_queue' => $listenQueue,
                'max_listen_queue' => $this->maxListenQueue,
            ];

            if ($listenQueue > $this->maxListenQueue) {
                return CheckResult::unhealthy(
                    self::NAME,
                    sprintf(
                        'PHP-FPM listen queue (%d) exceeded threshold (%d).',
                        $listenQueue,
                        $this->maxListenQueue,
                    ),
                    $metrics,
                );
            }

            if ($activeRatio >= $this->maxActiveRatio) {
                return CheckResult::unhealthy(
                    self::NAME,
                    sprintf(
                        'PHP-FPM active worker ratio %.4f reached threshold %.4f.',
                        $activeRatio,
                        $this->maxActiveRatio,
                    ),
                    $metrics,
                );
            }

            return CheckResult::healthy(self::NAME, metrics: $metrics);
        }

        private function resolveSocketUri(): string
        {
            if (str_starts_with($this->listen, '/')) {
                return "unix://{$this->listen}";
            }

            if (str_contains($this->listen, ':')) {
                return "tcp://{$this->listen}";
            }

            return "tcp://127.0.0.1:{$this->listen}";
        }

        private function buildFastCgiRequest(): string
        {
            $encodeLen = static fn (int $len): string => $len < 128 ? chr($len) : pack('N', $len | 0x80000000);
            $nvPair = static fn (string $k, string $v): string => $encodeLen(strlen($k)) . $encodeLen(strlen($v)) . $k . $v;
            $record = static function (int $type, string $content = ''): string {
                $len = strlen($content);
                $pad = (8 - ($len % 8)) % 8;

                return pack('CCnnCC', 1, $type, 1, $len, $pad, 0) . $content . str_repeat("\0", $pad);
            };

            $params = $nvPair('REQUEST_METHOD', 'GET')
                . $nvPair('SCRIPT_NAME', $this->statusPath)
                . $nvPair('SCRIPT_FILENAME', $this->statusPath)
                . $nvPair('QUERY_STRING', 'json');

            // FCGI_BEGIN_REQUEST (role=FCGI_RESPONDER=1) + FCGI_PARAMS + empty FCGI_PARAMS + empty FCGI_STDIN
            return $record(1, pack('nCCCCCC', 1, 0, 0, 0, 0, 0, 0))
                . $record(4, $params)
                . $record(4)
                . $record(5);
        }

        /**
         * @param resource $stream
         */
        private function readExact($stream, int $length, bool &$timedOut): ?string
        {
            $buffer = '';
            while (strlen($buffer) < $length) {
                $chunk = @fread($stream, $length - strlen($buffer));
                if ($chunk === false) {
                    return null;
                }

                if ($chunk === '') {
                    $meta = stream_get_meta_data($stream);
                    if ($meta['timed_out']) {
                        $timedOut = true;
                    }

                    return null;
                }

                $buffer .= $chunk;
            }

            return $buffer;
        }
    };

    $evaluator = new HealthEvaluator([
        new TempStorageCheck(
            minFreeBytes: $envInt('HEALTHZ_TEMP_MIN_FREE_BYTES'),
        ),
        new OpcacheCheck(
            failOnCacheFull: $envBool('HEALTHZ_OPCACHE_FAIL_ON_FULL'),
            minHitRateWhenFull: $envFloat('HEALTHZ_OPCACHE_MIN_HIT_RATE'),
        ),
        new PhpMemoryLimitCheck(
            maxRatio: $envFloat('HEALTHZ_PHP_MAX_MEMORY_RATIO'),
        ),
        new CgroupMemoryCheck(
            maxRatio: $envFloat('HEALTHZ_MAX_MEMORY_RATIO') ?? 0.85,
        ),
        new CgroupCpuCheck(
            maxRatio: $envFloat('HEALTHZ_MAX_CPU_RATIO'),
            minWindowMs: $envInt('HEALTHZ_CPU_MIN_WINDOW_MS'),
        ),
        $fpmPoolCheck,
    ]);

    $report = $evaluator->evaluate();

    http_response_code($report->isPassing() ? 200 : 503);
    echo json_encode($report->toArray(), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(
        [
            'passing' => false,
            'status' => 'unhealthy',
            'error' => $e->getMessage(),
        ],
        JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
    );
}
