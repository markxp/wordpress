<?php

declare(strict_types=1);

namespace Health\Checks;

use Closure;
use Health\CheckInterface;
use Health\CheckResult;
use Health\InvalidCheckConfigException;

final class TempStorageCheck implements CheckInterface
{
    public const NAME = 'temp_storage';

    private readonly string $directory;

    private readonly int $minFreeBytes;

    public function __construct(
        ?string $directory = null,
        ?int $minFreeBytes = null,
        private readonly ?Closure $freeSpaceReader = null,
        private readonly ?Closure $probeWriter = null,
    ) {
        $dir = $directory ?? sys_get_temp_dir();
        if (
            $dir === ''
            || $dir !== trim($dir)
            || !str_starts_with($dir, '/')
            || str_contains($dir, "\0")
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $dir) === 1
        ) {
            throw new InvalidCheckConfigException(
                sprintf('Invalid temporary directory "%s": expected a normalized absolute path without "..".', $dir),
            );
        }

        $minBytes = $minFreeBytes ?? 0;
        if ($minBytes < 0) {
            throw new InvalidCheckConfigException('minFreeBytes must be >= 0.');
        }

        $normalized = rtrim($dir, '/');
        $this->directory = $normalized !== '' ? $normalized : '/';
        $this->minFreeBytes = $minBytes;
    }

    public function check(): CheckResult
    {
        $metrics = [
            'directory' => $this->directory,
        ];

        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            return CheckResult::unhealthy(
                self::NAME,
                sprintf('Temporary directory "%s" is missing or not writable.', $this->directory),
                $metrics,
            );
        }

        if ($this->minFreeBytes > 0) {
            $free = $this->freeSpaceReader !== null
                ? ($this->freeSpaceReader)($this->directory)
                : (function_exists('disk_free_space') ? @disk_free_space($this->directory) : false);

            if (is_int($free) || is_float($free)) {
                $freeInt = (int) $free;
                $metrics['free_bytes'] = $freeInt;
                $metrics['min_free_bytes'] = $this->minFreeBytes;

                if ($freeInt < $this->minFreeBytes) {
                    return CheckResult::unhealthy(
                        self::NAME,
                        sprintf('Free space (%d bytes) is below minimum (%d bytes).', $freeInt, $this->minFreeBytes),
                        $metrics,
                    );
                }
            }
        }

        $prefix = $this->directory === '/' ? '' : $this->directory;
        $probeFile = $prefix . '/.health-probe-' . getmypid() . '-' . bin2hex(random_bytes(6));

        if ($this->probeWriter !== null) {
            $ok = (bool) ($this->probeWriter)($probeFile);
            if (!$ok) {
                if (file_exists($probeFile)) {
                    @unlink($probeFile);
                }

                return CheckResult::unhealthy(
                    self::NAME,
                    'Failed to write and unlink probe file in temporary directory.',
                    $metrics,
                );
            }

            return CheckResult::healthy(self::NAME, metrics: $metrics);
        }

        $written = @file_put_contents($probeFile, 'ok', LOCK_EX);
        $exists = file_exists($probeFile);
        $unlinked = $exists ? @unlink($probeFile) : false;

        if ($written !== 2 || !$unlinked) {
            return CheckResult::unhealthy(
                self::NAME,
                'Failed to write and unlink probe file in temporary directory.',
                $metrics,
            );
        }

        return CheckResult::healthy(self::NAME, metrics: $metrics);
    }
}
