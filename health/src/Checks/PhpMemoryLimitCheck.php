<?php

declare(strict_types=1);

namespace Health\Checks;

use Health\CheckInterface;
use Health\CheckResult;
use Health\InvalidCheckConfigException;

final class PhpMemoryLimitCheck implements CheckInterface
{
    public const NAME = 'php_memory_limit';

    public function __construct(
        private readonly float $maxRatio = 0.85,
        private readonly ?int $currentUsageBytes = null,
        private readonly ?string $memoryLimitRaw = null,
    ) {
        if (!is_finite($maxRatio) || ($maxRatio !== 0.0 && ($maxRatio <= 0.0 || $maxRatio > 1.0))) {
            throw new InvalidCheckConfigException('maxRatio must be 0.0 (disabled) or in (0.0, 1.0].');
        }

        if ($currentUsageBytes !== null && $currentUsageBytes < 0) {
            throw new InvalidCheckConfigException('currentUsageBytes must be >= 0.');
        }
    }

    public function check(): CheckResult
    {
        if ($this->maxRatio === 0.0) {
            return CheckResult::skipped(self::NAME, 'Check disabled via maxRatio=0.');
        }

        $rawLimit = trim($this->memoryLimitRaw ?? (string) ini_get('memory_limit'));
        if ($rawLimit === '' || $rawLimit === '-1') {
            return CheckResult::skipped(self::NAME, 'PHP memory_limit is unlimited (-1).');
        }

        $limitBytes = self::parseBytes($rawLimit);
        if ($limitBytes === null || $limitBytes <= 0) {
            return CheckResult::skipped(self::NAME, sprintf('Unrecognized PHP memory_limit "%s".', $rawLimit));
        }

        $usage = $this->currentUsageBytes ?? memory_get_usage(true);
        $ratio = $usage / $limitBytes;

        $metrics = [
            'usage_bytes' => $usage,
            'limit_bytes' => $limitBytes,
            'usage_ratio' => round($ratio, 4),
            'max_ratio' => $this->maxRatio,
        ];

        if ($ratio >= $this->maxRatio) {
            return CheckResult::unhealthy(
                self::NAME,
                sprintf('PHP worker memory usage ratio %.4f reached threshold %.4f.', $ratio, $this->maxRatio),
                $metrics,
            );
        }

        return CheckResult::healthy(self::NAME, metrics: $metrics);
    }

    private static function parseBytes(string $raw): ?int
    {
        if (preg_match('/^(\d+)\s*([KMG])?$/i', trim($raw), $matches) !== 1) {
            return null;
        }

        $value = (int) $matches[1];
        $unit = strtoupper($matches[2] ?? '');

        return match ($unit) {
            'K' => $value * 1024,
            'M' => $value * 1024 * 1024,
            'G' => $value * 1024 * 1024 * 1024,
            default => $value,
        };
    }
}
