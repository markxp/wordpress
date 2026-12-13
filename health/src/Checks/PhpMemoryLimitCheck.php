<?php

declare(strict_types=1);

namespace Health\Checks;

use Health\CheckInterface;
use Health\CheckResult;
use Health\InvalidCheckConfigException;

final class PhpMemoryLimitCheck implements CheckInterface
{
    public const NAME = 'php_memory_limit';

    private readonly float $maxRatio;

    private readonly int $limitBytes;

    public function __construct(
        ?float $maxRatio = null,
        private readonly ?int $currentUsageBytes = null,
        ?string $memoryLimitRaw = null,
    ) {
        $ratio = $maxRatio ?? 0.85;
        if (!is_finite($ratio) || $ratio <= 0.0 || $ratio > 1.0) {
            throw new InvalidCheckConfigException('maxRatio must be in (0.0, 1.0].');
        }

        if ($currentUsageBytes !== null && $currentUsageBytes < 0) {
            throw new InvalidCheckConfigException('currentUsageBytes must be >= 0.');
        }

        $rawLimit = $memoryLimitRaw ?? (string) ini_get('memory_limit');
        if ($rawLimit === '' || $rawLimit !== trim($rawLimit)) {
            throw new InvalidCheckConfigException(
                sprintf('Invalid PHP memory_limit "%s": expected "-1" or a positive integer with optional K/M/G suffix.', $rawLimit),
            );
        }

        if ($rawLimit === '-1') {
            $this->limitBytes = -1;
        } else {
            $parsed = self::parseBytes($rawLimit);
            if ($parsed === null || $parsed <= 0) {
                throw new InvalidCheckConfigException(
                    sprintf('Invalid PHP memory_limit "%s": expected "-1" or a positive integer with optional K/M/G suffix.', $rawLimit),
                );
            }
            $this->limitBytes = $parsed;
        }

        $this->maxRatio = $ratio;
    }

    public function check(): CheckResult
    {
        if ($this->limitBytes === -1) {
            return CheckResult::skipped(self::NAME, 'PHP memory_limit is unlimited (-1).');
        }

        $usage = $this->currentUsageBytes ?? memory_get_usage(true);
        $ratio = $usage / $this->limitBytes;

        $metrics = [
            'usage_bytes' => $usage,
            'limit_bytes' => $this->limitBytes,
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
        if (preg_match('/^(\d+)([KMG])?$/i', $raw, $matches) !== 1) {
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
