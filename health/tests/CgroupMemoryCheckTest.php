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

    public function testSkippedWhenMemoryMaxIsUnlimited(): void
    {
        $this->seedMemoryFiles("max\n", "1024\n");

        $result = (new CgroupMemoryCheck(null, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Skipped, $result->status);
    }

    public function testSubtractsInactiveFileFromMemoryCurrent(): void
    {
        // max = 1000 MiB, current = 900 MiB, inactive_file = 400 MiB => working set = 500 MiB (0.50 < 0.85)
        $this->seedMemoryFiles(
            (string) (1000 * 1024 * 1024),
            (string) (900 * 1024 * 1024),
            "anon 450000000\ninactive_file " . (400 * 1024 * 1024) . "\nactive_file 1000\n",
        );

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(500 * 1024 * 1024, $result->metrics['working_set_bytes']);
        $this->assertSame(0.5, $result->metrics['usage_ratio']);
    }

    public function testClampsWorkingSetToZeroWhenInactiveFileExceedsCurrent(): void
    {
        $this->seedMemoryFiles('1000', '200', "inactive_file 500\n");

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(0, $result->metrics['working_set_bytes']);
    }

    public function testWorksWhenOptionalMemoryStatFileIsAbsent(): void
    {
        $this->seedMemoryFiles("1000\n", "400\n");

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame(0, $result->metrics['inactive_file_bytes']);
        $this->assertSame(400, $result->metrics['working_set_bytes']);
    }

    public function testUnhealthyWhenWorkingSetReachesThreshold(): void
    {
        $this->seedMemoryFiles('1000', '950', "inactive_file 100\n");

        $result = (new CgroupMemoryCheck(0.85, $this->cgroupDir))->check();

        $this->assertSame(CheckStatus::Unhealthy, $result->status);
        $this->assertSame(850, $result->metrics['working_set_bytes']);
        $this->assertSame(0.85, $result->metrics['usage_ratio']);
    }

    public function testPanicsWhenControllerFilesAreMissingOrRatiosAreInvalid(): void
    {
        try {
            new CgroupMemoryCheck(0.85, $this->cgroupDir);
            $this->fail('Expected InvalidCheckConfigException when memory.max and memory.current are missing.');
        } catch (InvalidCheckConfigException) {
        }

        $this->seedMemoryFiles('1000', '400');

        foreach ([0.0, -0.1, 1.1, NAN] as $badRatio) {
            try {
                new CgroupMemoryCheck($badRatio, $this->cgroupDir);
                $this->fail(sprintf('Expected InvalidCheckConfigException for maxRatio=%s.', (string) $badRatio));
            } catch (InvalidCheckConfigException) {
            }
        }

        $this->assertTrue(true);
    }

    public function testPanicsOnMalformedOrNonPositiveMemoryFiles(): void
    {
        $badPairs = [
            ["0\n", "500\n"],
            ["corrupt\n", "500\n"],
            ["1000\n", "-5\n"],
            ["1000\n", "abc\n"],
        ];

        foreach ($badPairs as [$max, $current]) {
            $this->seedMemoryFiles($max, $current);
            $check = new CgroupMemoryCheck(0.85, $this->cgroupDir);

            try {
                $check->check();
                $this->fail(sprintf('Expected InvalidCheckConfigException for memory.max="%s", memory.current="%s".', trim($max), trim($current)));
            } catch (InvalidCheckConfigException) {
            }
        }

        $this->assertTrue(true);
    }

    private function seedMemoryFiles(string $max, string $current, ?string $stat = null): void
    {
        file_put_contents($this->cgroupDir . '/memory.max', $max);
        file_put_contents($this->cgroupDir . '/memory.current', $current);
        if ($stat !== null) {
            file_put_contents($this->cgroupDir . '/memory.stat', $stat);
        }
    }
}
