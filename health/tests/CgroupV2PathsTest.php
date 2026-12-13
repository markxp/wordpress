<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\InvalidCheckConfigException;
use Health\Support\CgroupV2Paths;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class CgroupV2PathsTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/health-cgroup-paths-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function testExplicitExistingCgroupPathIsNormalizedAndReturned(): void
    {
        $custom = $this->tempDir . '/custom-cgroup';
        mkdir($custom, 0755, true);

        $this->assertSame($custom, CgroupV2Paths::resolve($custom . '/'));
    }

    public function testInvalidOrMissingExplicitCgroupPathPanics(): void
    {
        $invalidPaths = [
            '',
            '   ',
            'relative/path',
            ' ' . $this->tempDir,
            $this->tempDir . '/../escape',
            $this->tempDir . '/does-not-exist',
        ];

        foreach ($invalidPaths as $badPath) {
            try {
                CgroupV2Paths::resolve($badPath);
                $this->fail(sprintf('Expected InvalidCheckConfigException for explicit cgroupPath "%s".', $badPath));
            } catch (InvalidCheckConfigException) {
            }
        }

        $this->assertTrue(true);
    }

    public function testResolvesProcSelfCgroupUnifiedV2SliceAndRoot(): void
    {
        $mount = $this->tempDir . '/cgroup';
        $sliceDir = $mount . '/user.slice/app.scope';
        mkdir($sliceDir, 0755, true);

        $procFile = $this->tempDir . '/proc_cgroup';
        file_put_contents($procFile, "0::/user.slice/app.scope\n");
        $this->assertSame($sliceDir, CgroupV2Paths::resolve(null, $mount, $procFile));

        $rootProc = $this->tempDir . '/root_cgroup';
        file_put_contents($rootProc, "0::/\n");
        $this->assertSame($mount, CgroupV2Paths::resolve(null, $mount, $rootProc));
    }

    public function testPanicsOnCgroupV1HybridMissingOrInvalidSlice(): void
    {
        $mount = $this->tempDir . '/cgroup';
        $sliceDir = $mount . '/user.slice/app.scope';
        mkdir($sliceDir, 0755, true);

        $hybridProc = $this->tempDir . '/hybrid_cgroup';
        file_put_contents($hybridProc, "11:pids:/user.slice\n0::/user.slice/app.scope\n");

        $v1OnlyProc = $this->tempDir . '/v1_cgroup';
        file_put_contents($v1OnlyProc, "5:memory:/foo\n");

        $missingSliceProc = $this->tempDir . '/missing_slice_cgroup';
        file_put_contents($missingSliceProc, "0::/kubepods.slice/missing\n");

        $traversalProc = $this->tempDir . '/traversal_cgroup';
        file_put_contents($traversalProc, "0::/../escape\n");

        $emptyProc = $this->tempDir . '/empty_cgroup';
        file_put_contents($emptyProc, "\n");

        $cases = [
            [$mount, $hybridProc],
            [$mount, $v1OnlyProc],
            [$mount, $missingSliceProc],
            [$mount, $traversalProc],
            [$mount, $emptyProc],
            [$mount, $this->tempDir . '/missing-proc-file'],
            [$this->tempDir . '/missing-mount', $hybridProc],
            ['relative/mount', $hybridProc],
        ];

        foreach ($cases as [$testMount, $testProc]) {
            try {
                CgroupV2Paths::resolve(null, $testMount, $testProc);
                $this->fail(sprintf('Expected InvalidCheckConfigException for mount="%s", proc="%s".', $testMount, $testProc));
            } catch (InvalidCheckConfigException) {
            }
        }

        $this->assertTrue(true);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
