<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\Checks\CgroupCpuCheck;
use Health\CheckStatus;
use Health\InvalidCheckConfigException;
use PHPUnit\Framework\TestCase;

class CgroupCpuCheckTest extends TestCase
{
    private string $tempDir;

    private string $cgroupDir;

    private string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/health-cgroup-cpu-' . bin2hex(random_bytes(6));
        $this->cgroupDir = $this->tempDir . '/cgroup';
        $this->stateFile = $this->tempDir . '/cpu.state';
        mkdir($this->cgroupDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->cgroupDir, $this->tempDir] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        parent::tearDown();
    }

    public function testSkippedWhenFilesAbsentOrUnlimitedOrDisabled(): void
    {
        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $this->stateFile))->check()->status,
        );

        file_put_contents($this->cgroupDir . '/cpu.max', "max 100000\n");
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 1000\n");

        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $this->stateFile))->check()->status,
        );

        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupCpuCheck(0.0, 100, $this->cgroupDir, $this->stateFile))->check()->status,
        );
    }

    public function testSlidingWindowAndMinWindowCachingLifecycle(): void
    {
        // 1.0 effective core (100000 quota per 100000 period)
        file_put_contents($this->cgroupDir . '/cpu.max', "100000 100000\n");
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 1000000\n");

        $nowNs = 1_000_000_000;
        $check = new CgroupCpuCheck(
            maxRatio: 0.90,
            minWindowMs: 100,
            cgroupPath: $this->cgroupDir,
            stateFile: $this->stateFile,
            monotonicClockNs: static function () use (&$nowNs): int {
                return $nowNs;
            },
        );

        // First call records baseline
        $first = $check->check();
        $this->assertSame(CheckStatus::Healthy, $first->status);
        $this->assertSame(1.0, $first->metrics['effective_cores']);

        // Sub-100ms call reuses awaiting window without overwriting baseline
        $nowNs = 1_020_000_000; // +20ms
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 1019000\n");
        $withinInitialWindow = $check->check();
        $this->assertSame(CheckStatus::Healthy, $withinInitialWindow->status);
        $this->assertTrue($withinInitialWindow->metrics['cached']);

        // +1000ms from baseline with 400_000 usec CPU => 0.40 ratio -> Healthy
        $nowNs = 2_000_000_000;
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 1400000\n");
        $healthySample = $check->check();
        $this->assertSame(CheckStatus::Healthy, $healthySample->status);
        $this->assertSame(0.4, $healthySample->metrics['usage_ratio']);
        $this->assertFalse($healthySample->metrics['cached']);

        // +1000ms with 950_000 usec CPU => 0.95 ratio >= 0.90 -> Unhealthy
        $nowNs = 3_000_000_000;
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 2350000\n");
        $saturatedSample = $check->check();
        $this->assertSame(CheckStatus::Unhealthy, $saturatedSample->status);
        $this->assertSame(0.95, $saturatedSample->metrics['usage_ratio']);

        // +10ms inside minWindowMs after Unhealthy => stays cached Unhealthy
        $nowNs = 3_010_000_000;
        $cachedUnhealthy = $check->check();
        $this->assertSame(CheckStatus::Unhealthy, $cachedUnhealthy->status);
        $this->assertTrue($cachedUnhealthy->metrics['cached']);

        // +1000ms with 100_000 usec CPU => 0.10 ratio -> recovers to Healthy
        $nowNs = 4_000_000_000;
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 2450000\n");
        $recovered = $check->check();
        $this->assertSame(CheckStatus::Healthy, $recovered->status);
        $this->assertSame(0.1, $recovered->metrics['usage_ratio']);
    }

    public function testCorruptedStateFileResetsBaselineCleanly(): void
    {
        file_put_contents($this->cgroupDir . '/cpu.max', "200000 100000\n");
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 500000\n");
        file_put_contents($this->stateFile, '{not-valid-json');

        $result = (new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $this->stateFile))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(2.0, $result->metrics['effective_cores']);
    }

    public function testRejectsInvalidThresholdsOrPaths(): void
    {
        try {
            new CgroupCpuCheck(1.2, 100, $this->cgroupDir, $this->stateFile);
            $this->fail('Expected InvalidCheckConfigException for maxRatio > 1.0.');
        } catch (InvalidCheckConfigException) {
        }

        try {
            new CgroupCpuCheck(0.90, 0, $this->cgroupDir, $this->stateFile);
            $this->fail('Expected InvalidCheckConfigException for minWindowMs < 1.');
        } catch (InvalidCheckConfigException) {
        }

        $this->expectException(InvalidCheckConfigException::class);
        new CgroupCpuCheck(0.90, 100, $this->cgroupDir, '   ');
    }
}
