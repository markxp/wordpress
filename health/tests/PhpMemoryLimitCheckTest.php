<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\Checks\PhpMemoryLimitCheck;
use Health\CheckStatus;
use Health\InvalidCheckConfigException;
use PHPUnit\Framework\TestCase;

class PhpMemoryLimitCheckTest extends TestCase
{
    public function testSkippedWhenDisabledOrUnlimited(): void
    {
        $this->assertSame(
            CheckStatus::Skipped,
            (new PhpMemoryLimitCheck(0.0, 1024, '128M'))->check()->status,
        );

        $this->assertSame(
            CheckStatus::Skipped,
            (new PhpMemoryLimitCheck(0.85, 1024, '-1'))->check()->status,
        );
    }

    public function testParsesKilobyteMegabyteGigabyteAndRawByteLimits(): void
    {
        $kb = (new PhpMemoryLimitCheck(0.85, 512 * 1024, '1024K'))->check();
        $this->assertSame(CheckStatus::Healthy, $kb->status);
        $this->assertSame(1024 * 1024, $kb->metrics['limit_bytes']);

        $mb = (new PhpMemoryLimitCheck(0.85, 100 * 1024 * 1024, '128M'))->check();
        $this->assertSame(CheckStatus::Healthy, $mb->status);
        $this->assertSame(128 * 1024 * 1024, $mb->metrics['limit_bytes']);

        $gb = (new PhpMemoryLimitCheck(0.85, 512 * 1024 * 1024, '1G'))->check();
        $this->assertSame(CheckStatus::Healthy, $gb->status);
        $this->assertSame(1024 * 1024 * 1024, $gb->metrics['limit_bytes']);

        $raw = (new PhpMemoryLimitCheck(0.85, 900, '1000'))->check();
        $this->assertSame(CheckStatus::Unhealthy, $raw->status);
    }

    public function testUnhealthyWhenRatioMeetsOrExceedsThreshold(): void
    {
        $limit = 100 * 1024 * 1024;
        $usage = 85 * 1024 * 1024;

        $result = (new PhpMemoryLimitCheck(0.85, $usage, '100M'))->check();

        $this->assertSame(CheckStatus::Unhealthy, $result->status);
        $this->assertSame($limit, $result->metrics['limit_bytes']);
        $this->assertSame(0.85, $result->metrics['usage_ratio']);
    }

    public function testRejectsInvalidRatioOrNegativeUsage(): void
    {
        try {
            new PhpMemoryLimitCheck(1.5);
            $this->fail('Expected InvalidCheckConfigException for maxRatio > 1.0.');
        } catch (InvalidCheckConfigException) {
        }

        try {
            new PhpMemoryLimitCheck(NAN);
            $this->fail('Expected InvalidCheckConfigException for NAN.');
        } catch (InvalidCheckConfigException) {
        }

        $this->expectException(InvalidCheckConfigException::class);
        new PhpMemoryLimitCheck(0.85, -1);
    }

    public function testUnrecognizedMemoryLimitStringsReturnSkipped(): void
    {
        foreach (['', '0', 'invalid', '128T'] as $badLimit) {
            $this->assertSame(
                CheckStatus::Skipped,
                (new PhpMemoryLimitCheck(0.85, 1024, $badLimit))->check()->status,
            );
        }
    }

    public function testDefaultCurrentUsageReaderExecutesCleanly(): void
    {
        $result = (new PhpMemoryLimitCheck(0.99, null, '4G'))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertGreaterThan(0, $result->metrics['usage_bytes']);
    }
}
