<?php

declare(strict_types=1);

namespace Health\Tests;

use Health\Checks\TempStorageCheck;
use Health\CheckStatus;
use Health\InvalidCheckConfigException;
use PHPUnit\Framework\TestCase;

class TempStorageCheckTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/health-temp-check-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            @chmod($this->tempDir, 0755);
            foreach (glob($this->tempDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            foreach (glob($this->tempDir . '/.*') ?: [] as $file) {
                $base = basename($file);
                if ($base !== '.' && $base !== '..') {
                    @unlink($file);
                }
            }
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function testHealthyWritableDirectoryWritesAndCleansProbeFile(): void
    {
        $result = (new TempStorageCheck($this->tempDir))->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
        $this->assertSame($this->tempDir, $result->metrics['directory']);
        $this->assertSame([], glob($this->tempDir . '/.health-probe-*'));
    }

    public function testMissingDirectoryOrRegularFileReturnsUnhealthy(): void
    {
        $missingResult = (new TempStorageCheck($this->tempDir . '/does-not-exist'))->check();
        $this->assertSame(CheckStatus::Unhealthy, $missingResult->status);

        $regularFile = $this->tempDir . '/not-a-dir';
        file_put_contents($regularFile, 'x');
        $fileResult = (new TempStorageCheck($regularFile))->check();
        $this->assertSame(CheckStatus::Unhealthy, $fileResult->status);
    }

    public function testReadOnlyDirectoryReturnsUnhealthy(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root user bypasses directory write permissions.');
        }

        chmod($this->tempDir, 0555);
        $result = (new TempStorageCheck($this->tempDir))->check();

        $this->assertSame(CheckStatus::Unhealthy, $result->status);
    }

    public function testMinFreeBytesThresholdCheck(): void
    {
        $healthy = (new TempStorageCheck($this->tempDir, 1))->check();
        $this->assertSame(CheckStatus::Healthy, $healthy->status);
        $this->assertGreaterThanOrEqual(1, $healthy->metrics['free_bytes']);

        $unhealthy = (new TempStorageCheck($this->tempDir, PHP_INT_MAX))->check();
        $this->assertSame(CheckStatus::Unhealthy, $unhealthy->status);
    }

    public function testPanicsOnInvalidDirectoryOrNegativeMinFreeBytes(): void
    {
        foreach (['', '   ', 'relative/dir', ' ' . $this->tempDir, $this->tempDir . '/../escape'] as $badDir) {
            try {
                new TempStorageCheck($badDir);
                $this->fail(sprintf('Expected InvalidCheckConfigException for directory="%s".', $badDir));
            } catch (InvalidCheckConfigException) {
            }
        }

        $this->expectException(InvalidCheckConfigException::class);
        new TempStorageCheck($this->tempDir, -1);
    }

    public function testDefaultSystemTempDirectoryWorks(): void
    {
        $result = (new TempStorageCheck())->check();

        $this->assertSame(CheckStatus::Healthy, $result->status);
    }

    public function testInjectableFreeSpaceAndProbeWriterSeams(): void
    {
        $exactBoundary = (new TempStorageCheck(
            $this->tempDir,
            1024,
            freeSpaceReader: static fn (string $dir): float => 1024.0,
        ))->check();
        $this->assertSame(CheckStatus::Healthy, $exactBoundary->status);
        $this->assertSame(1024, $exactBoundary->metrics['free_bytes']);

        $belowMinimum = (new TempStorageCheck(
            $this->tempDir,
            1024,
            freeSpaceReader: static fn (string $dir): float => 1023.0,
        ))->check();
        $this->assertSame(CheckStatus::Unhealthy, $belowMinimum->status);

        $unavailableFreeSpace = (new TempStorageCheck(
            $this->tempDir,
            1024,
            freeSpaceReader: static fn (string $dir): false => false,
        ))->check();
        $this->assertSame(CheckStatus::Healthy, $unavailableFreeSpace->status);

        $writeFailure = (new TempStorageCheck(
            $this->tempDir,
            0,
            probeWriter: static fn (string $probeFile): bool => false,
        ))->check();
        $this->assertSame(CheckStatus::Unhealthy, $writeFailure->status);
    }
}
