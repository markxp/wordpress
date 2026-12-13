<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\Checks\CgroupMemoryCheck;
use Health\CheckStatus;
use Health\InvalidCheckConfigException;
use PHPUnit\Framework\TestCase;

class CgroupMemoryCheckTest extends TestCase
{
    private string $cgroupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cgroupDir = sys_get_temp_dir() . '/health-cgroup-mem-' . bin2hex(random_bytes(6));
        mkdir($this->cgroupDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cgroupDir)) {
            foreach (glob($this->cgroupDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->cgroupDir);
        }
        parent::tearDown();
    }

    public function testSkippedWhenFilesAbsentOrUnlimitedOrDisabled(): void
    {
        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check()->status,
        );

        file_put_contents($this->cgroupDir . '/memory.max', "max\n");
        file_put_contents($this->cgroupDir . '/memory.current', "1024\n");

        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check()->status,
        );

        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.0, $this->cgroupDir))->check()->status,
        );
    }

    public function testSubtractsInactiveFileFromMemoryCurrent(): void
    {
        // max = 1000 MiB, current = 900 MiB, inactive_file = 400 MiB => working set = 500 MiB (0.50 < 0.85)
        file_put_contents($this->cgroupDir . '/memory.max', (string) (1000 * 1024 * 1024));
        file_put_contents($this->cgroupDir . '/memory.current', (string) (900 * 1024 * 1024));
        file_put_contents(
            $this->cgroupDir . '/memory.stat',
            "anon 450000000\ninactive_file " . (400 * 1024 * 1024) . "\nactive_file 1000\n",
        );

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(500 * 1024 * 1024, $result->metrics['working_set_bytes']);
        $this->assertSame(0.5, $result->metrics['usage_ratio']);
    }

    public function testClampsWorkingSetToZeroWhenInactiveFileExceedsCurrent(): void
    {
        file_put_contents($this->cgroupDir . '/memory.max', '1000');
        file_put_contents($this->cgroupDir . '/memory.current', '200');
        file_put_contents($this->cgroupDir . '/memory.stat', "inactive_file 500\n");

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(0, $result->metrics['working_set_bytes']);
    }

    public function testUnhealthyWhenWorkingSetReachesThreshold(): void
    {
        file_put_contents($this->cgroupDir . '/memory.max', '1000');
        file_put_contents($this->cgroupDir . '/memory.current', '950');
        file_put_contents($this->cgroupDir . '/memory.stat', "inactive_file 100\n");

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Unhealthy, $result->status);
        $this->assertSame(850, $result->metrics['working_set_bytes']);
        $this->assertSame(0.85, $result->metrics['usage_ratio']);
    }

    public function testRejectsInvalidMaxRatio(): void
    {
        $this->expectException(InvalidCheckConfigException::class);
        new CgroupMemoryCheck(-0.1, $this->cgroupDir);
    }

    public function testMalformedOrZeroMemoryFilesReturnSkipped(): void
    {
        file_put_contents($this->cgroupDir . '/memory.max', "0\n");
        file_put_contents($this->cgroupDir . '/memory.current', "500\n");
        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check()->status,
        );

        file_put_contents($this->cgroupDir . '/memory.max', "corrupt\n");
        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check()->status,
        );

        file_put_contents($this->cgroupDir . '/memory.max', "1000\n");
        file_put_contents($this->cgroupDir . '/memory.current', "-5\n");
        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check()->status,
        );

        file_put_contents($this->cgroupDir . '/memory.current', "abc\n");
        $this->assertSame(
            CheckStatus::Skipped,
            (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check()->status,
        );
    }

    public function testWorksWhenOptionalMemoryStatFileIsAbsent(): void
    {
        file_put_contents($this->cgroupDir . '/memory.max', "1000\n");
        file_put_contents($this->cgroupDir . '/memory.current', "400\n");

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(0, $result->metrics['inactive_file_bytes']);
        $this->assertSame(400, $result->metrics['working_set_bytes']);
    }
}
