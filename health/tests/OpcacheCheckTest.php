<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\Checks\OpcacheCheck;
use Health\CheckStatus;
use Health\InvalidCheckConfigException;
use PHPUnit\Framework\TestCase;

class OpcacheCheckTest extends TestCase
{
    public function testSkippedWhenStatusUnavailableOrOpcacheDisabled(): void
    {
        $notLoaded = (new OpcacheCheck(statusReader: static fn (): null => null))->check();
        $this->assertSame(CheckStatus::Skipped, $notLoaded->status);
        $this->assertSame('Zend OPcache extension is not loaded.', $notLoaded->reason);

        $unavailable = (new OpcacheCheck(statusReader: static fn (): false => false))->check();
        $this->assertSame(CheckStatus::Skipped, $unavailable->status);

        $disabled = (new OpcacheCheck(statusReader: static fn (): array => ['opcache_enabled' => false]))->check();
        $this->assertSame(CheckStatus::Skipped, $disabled->status);
    }

    public function testHealthyWhenEnabledAndNotWedged(): void
    {
        $check = new OpcacheCheck(
            statusReader: static fn (): array => [
                'opcache_enabled' => true,
                'cache_full' => false,
                'restart_pending' => false,
                'restart_in_progress' => false,
                'opcache_statistics' => [
                    'opcache_hit_rate' => 99.75,
                    'oom_restarts' => 0,
                ],
            ],
        );

        $result = $check->check();
        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(99.75, $result->metrics['hit_rate']);
    }

    public function testUnhealthyWhenRestartPendingAndCacheFull(): void
    {
        $check = new OpcacheCheck(
            statusReader: static fn (): array => [
                'opcache_enabled' => true,
                'cache_full' => true,
                'restart_pending' => true,
                'restart_in_progress' => false,
                'opcache_statistics' => [
                    'opcache_hit_rate' => 99.0,
                    'oom_restarts' => 2,
                ],
            ],
        );

        $result = $check->check();
        $this->assertSame(CheckStatus::Unhealthy, $result->status);
        $this->assertSame(2, $result->metrics['oom_restarts']);
    }

    public function testFailOnCacheFullRespectsHitRateThreshold(): void
    {
        $fullLowHitDefault = new OpcacheCheck(
            failOnCacheFull: false,
            minHitRateWhenFull: 95.0,
            statusReader: static fn (): array => [
                'opcache_enabled' => true,
                'cache_full' => true,
                'restart_pending' => false,
                'opcache_statistics' => ['opcache_hit_rate' => 70.0],
            ],
        );
        $this->assertSame(CheckStatus::Healthy, $fullLowHitDefault->check()->status);

        $fullHighHitStrict = new OpcacheCheck(
            failOnCacheFull: true,
            minHitRateWhenFull: 95.0,
            statusReader: static fn (): array => [
                'opcache_enabled' => true,
                'cache_full' => true,
                'restart_pending' => false,
                'opcache_statistics' => ['opcache_hit_rate' => 98.5],
            ],
        );
        $this->assertSame(CheckStatus::Healthy, $fullHighHitStrict->check()->status);

        $fullLowHitStrict = new OpcacheCheck(
            failOnCacheFull: true,
            minHitRateWhenFull: 95.0,
            statusReader: static fn (): array => [
                'opcache_enabled' => true,
                'cache_full' => true,
                'restart_pending' => false,
                'opcache_statistics' => ['opcache_hit_rate' => 70.0],
            ],
        );
        $this->assertSame(CheckStatus::Unhealthy, $fullLowHitStrict->check()->status);
    }

    public function testPanicsOnInvalidHitRateOrInvalidStatusReaderReturn(): void
    {
        try {
            new OpcacheCheck(minHitRateWhenFull: 101.0);
            $this->fail('Expected InvalidCheckConfigException for minHitRateWhenFull > 100.0.');
        } catch (InvalidCheckConfigException) {
        }

        $badReaderCheck = new OpcacheCheck(statusReader: static fn (): string => 'invalid');
        $this->expectException(InvalidCheckConfigException::class);
        $badReaderCheck->check();
    }

    public function testMissingOpcacheStatisticsSubarrayDefaultsCleanly(): void
    {
        $result = (new OpcacheCheck(
            statusReader: static fn (): array => [
                'opcache_enabled' => true,
                'cache_full' => false,
            ],
        ))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(100.0, $result->metrics['hit_rate']);
        $this->assertSame(0, $result->metrics['oom_restarts']);
    }

    public function testDefaultNativeStatusReaderExecutesWithoutError(): void
    {
        $result = (new OpcacheCheck())->check();

        $this->assertTrue(in_array($result->status, [CheckStatus::Healthy, CheckStatus::Skipped], true));
    }
}
