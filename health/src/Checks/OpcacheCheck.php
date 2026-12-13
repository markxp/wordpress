<?php

declare(strict_types=1);

namespace Health\Checks;

use Closure;
use Health\CheckInterface;
use Health\CheckResult;
use Health\InvalidCheckConfigException;

final class OpcacheCheck implements CheckInterface
{
    public const NAME = 'opcache';

    public function __construct(
        private readonly bool $failOnCacheFull = false,
        private readonly float $minHitRateWhenFull = 95.0,
        private readonly ?Closure $statusReader = null,
    ) {
        if (!is_finite($minHitRateWhenFull) || $minHitRateWhenFull < 0.0 || $minHitRateWhenFull > 100.0) {
            throw new InvalidCheckConfigException('minHitRateWhenFull must be between 0.0 and 100.0.');
        }
    }

    public function check(): CheckResult
    {
        if ($this->statusReader === null && !function_exists('opcache_get_status')) {
            return CheckResult::skipped(self::NAME, 'Zend OPcache extension is not loaded.');
        }

        $status = $this->statusReader !== null
            ? ($this->statusReader)()
            : @opcache_get_status(false);

        if (!is_array($status) || empty($status['opcache_enabled'])) {
            return CheckResult::skipped(self::NAME, 'Zend OPcache is disabled or status inspection is restricted.');
        }

        $cacheFull = !empty($status['cache_full']);
        $restartPending = !empty($status['restart_pending']);
        $restartInProgress = !empty($status['restart_in_progress']);

        $stats = is_array($status['opcache_statistics'] ?? null) ? $status['opcache_statistics'] : [];
        $hitRate = isset($stats['opcache_hit_rate']) && is_numeric($stats['opcache_hit_rate'])
            ? (float) $stats['opcache_hit_rate']
            : 100.0;
        $oomRestarts = isset($stats['oom_restarts']) && is_numeric($stats['oom_restarts'])
            ? (int) $stats['oom_restarts']
            : 0;

        $metrics = [
            'cache_full' => $cacheFull,
            'restart_pending' => $restartPending,
            'restart_in_progress' => $restartInProgress,
            'hit_rate' => round($hitRate, 2),
            'oom_restarts' => $oomRestarts,
        ];

        if ($restartPending && $cacheFull) {
            return CheckResult::unhealthy(
                self::NAME,
                'OPcache restart is pending while shared memory cache is full.',
                $metrics,
            );
        }

        if ($this->failOnCacheFull && $cacheFull && $hitRate < $this->minHitRateWhenFull) {
            return CheckResult::unhealthy(
                self::NAME,
                sprintf('OPcache is full with degraded hit rate (%.2f%% < %.2f%%).', $hitRate, $this->minHitRateWhenFull),
                $metrics,
            );
        }

        return CheckResult::healthy(self::NAME, metrics: $metrics);
    }
}
