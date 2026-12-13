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

    public function testSkippedWhenCpuMaxIsUnlimited(): void
    {
        $this->seedCpuFiles("max 100000\n", "usage_usec 1000\n");

        $result = (new CgroupCpuCheck(null, null, $this->cgroupDir, $this->stateFile))->check();

        $this->assertSame(CheckStatus::Skipped, $result->status);
    }

    public function testSlidingWindowAndMinWindowCachingLifecycle(): void
    {
        // 1.0 effective core (100000 quota per 100000 period)
        $this->seedCpuFiles("100000 100000\n", "usage_usec 1000000\n");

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

        // +30ms inside minWindowMs after Healthy => reuses cached Healthy ratio (0.40)
        $nowNs = 2_030_000_000;
        $cachedHealthy = $check->check();
        $this->assertSame(CheckStatus::Healthy, $cachedHealthy->status);
        $this->assertTrue($cachedHealthy->metrics['cached']);
        $this->assertSame(0.4, $cachedHealthy->metrics['usage_ratio']);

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

    public function testClockRollbackAndCounterRegressionResetBaselineCleanly(): void
    {
        $this->seedCpuFiles("100000 100000\n", "usage_usec 1000000\n");

        $nowNs = 2_000_000_000;
        $check = new CgroupCpuCheck(
            0.90,
            100,
            $this->cgroupDir,
            $this->stateFile,
            static function () use (&$nowNs): int {
                return $nowNs;
            },
        );

        $initial = $check->check();
        $this->assertSame(CheckStatus::Healthy, $initial->status);

        // Clock rollback ($nowNs <= prev['time_ns']) resets baseline cleanly
        $nowNs = 1_500_000_000;
        $rollback = $check->check();
        $this->assertSame(CheckStatus::Healthy, $rollback->status);
        $this->assertSame('Initial CPU baseline sample recorded.', $rollback->reason);

        // Counter regression (usage_usec < prev['usage_usec']) resets baseline cleanly
        $nowNs = 2_500_000_000;
        file_put_contents($this->cgroupDir . '/cpu.stat', "usage_usec 200000\n");
        $counterReset = $check->check();
        $this->assertSame(CheckStatus::Healthy, $counterReset->status);
        $this->assertSame('Initial CPU baseline sample recorded.', $counterReset->reason);
    }

    public function testMalformedStatePayloadsAndDefaultStateFileAreHandledCleanly(): void
    {
        $this->seedCpuFiles("200000 100000\n", "usage_usec 500000\n");

        $badStates = [
            '{not-valid-json',
            '',
            '{"time_ns":"bad","usage_usec":10}',
            '{"time_ns":100,"usage_usec":10,"last_ratio":"bad"}',
        ];

        foreach ($badStates as $badState) {
            file_put_contents($this->stateFile, $badState);
            $result = (new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $this->stateFile))->check();
            $this->assertSame(CheckStatus::Healthy, $result->status);
            $this->assertSame(2.0, $result->metrics['effective_cores']);
            $this->assertSame('Initial CPU baseline sample recorded.', $result->reason);
        }

        $defaultStatePath = sys_get_temp_dir() . '/.health-cgroup-cpu-' . substr(hash('sha256', $this->cgroupDir), 0, 12) . '.state';
        try {
            $defaultResult = (new CgroupCpuCheck(0.90, 100, $this->cgroupDir))->check();
            $this->assertSame(CheckStatus::Healthy, $defaultResult->status);
            $this->assertFileExists($defaultStatePath);
        } finally {
            @unlink($defaultStatePath);
        }
    }

    public function testPanicsWhenControllerFilesAreMissingOrArgumentsAreInvalid(): void
    {
        try {
            new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $this->stateFile);
            $this->fail('Expected InvalidCheckConfigException when cpu.max and cpu.stat are missing.');
        } catch (InvalidCheckConfigException) {
        }

        $this->seedCpuFiles("100000 100000\n", "usage_usec 1000\n");

        foreach ([0.0, -0.1, 1.2, NAN] as $badRatio) {
            try {
                new CgroupCpuCheck($badRatio, 100, $this->cgroupDir, $this->stateFile);
                $this->fail(sprintf('Expected InvalidCheckConfigException for maxRatio=%s.', (string) $badRatio));
            } catch (InvalidCheckConfigException) {
            }
        }

        try {
            new CgroupCpuCheck(0.90, 0, $this->cgroupDir, $this->stateFile);
            $this->fail('Expected InvalidCheckConfigException for minWindowMs=0.');
        } catch (InvalidCheckConfigException) {
        }

        $badStateFiles = [
            '',
            '   ',
            'cpu.state',
            $this->tempDir,
            $this->tempDir . '/../cpu.state',
            $this->tempDir . '/nonexistent-dir/cpu.state',
        ];

        foreach ($badStateFiles as $badStateFile) {
            try {
                new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $badStateFile);
                $this->fail(sprintf('Expected InvalidCheckConfigException for stateFile="%s".', $badStateFile));
            } catch (InvalidCheckConfigException) {
            }
        }

        $this->assertTrue(true);
    }

    public function testPanicsOnMalformedCpuMaxAndMissingUsageUsec(): void
    {
        $this->seedCpuFiles("100000 100000\n", "usage_usec 1000\n");
        $check = new CgroupCpuCheck(0.90, 100, $this->cgroupDir, $this->stateFile);

        foreach (["invalid\n", "100000\n", "0 100000\n", "100000 0\n", "max 0\n"] as $badCpuMax) {
            file_put_contents($this->cgroupDir . '/cpu.max', $badCpuMax);
            try {
                $check->check();
                $this->fail(sprintf('Expected InvalidCheckConfigException for cpu.max="%s".', trim($badCpuMax)));
            } catch (InvalidCheckConfigException) {
            }
        }

        file_put_contents($this->cgroupDir . '/cpu.max', "100000 100000\n");
        file_put_contents($this->cgroupDir . '/cpu.stat', "nr_periods 10\n");
        $this->expectException(InvalidCheckConfigException::class);
        $check->check();
    }

    private function seedCpuFiles(string $cpuMax, string $cpuStat): void
    {
        file_put_contents($this->cgroupDir . '/cpu.max', $cpuMax);
        file_put_contents($this->cgroupDir . '/cpu.stat', $cpuStat);
    }
}
