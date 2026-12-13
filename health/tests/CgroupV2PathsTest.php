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

    public function testExplicitCgroupPathIsNormalizedAndReturned(): void
    {
        $this->assertSame('/custom/cgroup', CgroupV2Paths::resolve(' /custom/cgroup/ '));
        $this->assertSame('/', CgroupV2Paths::resolve('/'));
    }

    public function testEmptyExplicitCgroupPathThrowsException(): void
    {
        $this->expectException(InvalidCheckConfigException::class);

        CgroupV2Paths::resolve('   ');
    }

    public function testResolvesProcSelfCgroupSliceWhenDirectoryExists(): void
    {
        $mount = $this->tempDir . '/cgroup';
        $sliceDir = $mount . '/user.slice/app.scope';
        mkdir($sliceDir, 0755, true);

        $procFile = $this->tempDir . '/proc_cgroup';
        file_put_contents($procFile, "0::/user.slice/app.scope\n");

        $this->assertSame($sliceDir, CgroupV2Paths::resolve(null, $mount, $procFile));
    }

    public function testSkipsCgroupV1LinesBeforeResolvingUnifiedV2Slice(): void
    {
        $mount = $this->tempDir . '/cgroup';
        $sliceDir = $mount . '/user.slice/app.scope';
        mkdir($sliceDir, 0755, true);

        $procFile = $this->tempDir . '/proc_cgroup';
        file_put_contents($procFile, "11:pids:/user.slice\n5:memory:/user.slice\n0::/user.slice/app.scope\n");

        $this->assertSame($sliceDir, CgroupV2Paths::resolve(null, $mount, $procFile));
    }

    public function testFallsBackToMountWhenSliceDirectoryDoesNotExist(): void
    {
        $mount = $this->tempDir . '/cgroup';
        mkdir($mount, 0755, true);

        $procFile = $this->tempDir . '/proc_cgroup';
        file_put_contents($procFile, "0::/kubepods.slice/pod123\n");

        $this->assertSame($mount, CgroupV2Paths::resolve(null, $mount, $procFile));
    }

    public function testFallsBackToMountForRootSliceOrTraversalOrMissingProcFile(): void
    {
        $mount = $this->tempDir . '/cgroup';
        mkdir($mount, 0755, true);

        $rootProc = $this->tempDir . '/root_cgroup';
        file_put_contents($rootProc, "0::/\n");
        $this->assertSame($mount, CgroupV2Paths::resolve(null, $mount, $rootProc));

        $traversalProc = $this->tempDir . '/traversal_cgroup';
        file_put_contents($traversalProc, "0::/../escape\n");
        $this->assertSame($mount, CgroupV2Paths::resolve(null, $mount, $traversalProc));

        $this->assertSame($mount, CgroupV2Paths::resolve(null, $mount, $this->tempDir . '/missing'));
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
