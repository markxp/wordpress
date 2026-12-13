<?php

declare(strict_types=1);

namespace Health\Checks;

use Closure;
use Health\CheckInterface;
use Health\CheckResult;
use Health\InvalidCheckConfigException;
use Health\Support\CgroupV2Paths;

final class CgroupCpuCheck implements CheckInterface
{
    public const NAME = 'cgroup_cpu';

    private readonly float $maxRatio;

    private readonly int $minWindowMs;

    private readonly string $cgroupPath;

    private readonly string $stateFile;

    public function __construct(
        ?float $maxRatio = null,
        ?int $minWindowMs = null,
        ?string $cgroupPath = null,
        ?string $stateFile = null,
        private readonly ?Closure $monotonicClockNs = null,
    ) {
        $ratio = $maxRatio ?? 0.90;
        if (!is_finite($ratio) || $ratio <= 0.0 || $ratio > 1.0) {
            throw new InvalidCheckConfigException('maxRatio must be in (0.0, 1.0].');
        }

        $windowMs = $minWindowMs ?? 100;
        if ($windowMs < 1) {
            throw new InvalidCheckConfigException('minWindowMs must be >= 1.');
        }

        $this->maxRatio = $ratio;
        $this->minWindowMs = $windowMs;
        $this->cgroupPath = CgroupV2Paths::resolve($cgroupPath);

        $cpuMaxFile = $this->cgroupPath . '/cpu.max';
        $cpuStatFile = $this->cgroupPath . '/cpu.stat';
        if (!is_file($cpuMaxFile) || !is_readable($cpuMaxFile) || !is_file($cpuStatFile) || !is_readable($cpuStatFile)) {
            throw new InvalidCheckConfigException(
                sprintf('Cgroup v2 cpu controller files (cpu.max, cpu.stat) are missing or unreadable in "%s".', $this->cgroupPath),
            );
        }

        if ($stateFile !== null) {
            if (
                $stateFile === ''
                || $stateFile !== trim($stateFile)
                || !str_starts_with($stateFile, '/')
                || str_contains($stateFile, "\0")
                || preg_match('#(?:^|/)\.\.(?:/|$)#', $stateFile) === 1
                || is_dir($stateFile)
                || !is_dir(dirname($stateFile))
            ) {
                throw new InvalidCheckConfigException(sprintf('Invalid stateFile "%s".', $stateFile));
            }
            $this->stateFile = $stateFile;
        } else {
            $tmp = rtrim(sys_get_temp_dir(), '/');
            $tmpDir = $tmp !== '' ? $tmp : '/tmp';
            $this->stateFile = $tmpDir . '/.health-cgroup-cpu-' . substr(hash('sha256', $this->cgroupPath), 0, 12) . '.state';
        }
    }

    public function check(): CheckResult
    {
        $cpuMaxFile = $this->cgroupPath . '/cpu.max';
        $cpuStatFile = $this->cgroupPath . '/cpu.stat';

        $cpuMaxRaw = trim((string) @file_get_contents($cpuMaxFile));
        $parts = preg_split('/\s+/', $cpuMaxRaw) ?: [];
        if (count($parts) !== 2 || !ctype_digit($parts[1]) || (int) $parts[1] <= 0) {
            throw new InvalidCheckConfigException(
                sprintf('Malformed cgroup v2 cpu.max "%s" in "%s".', $cpuMaxRaw, $this->cgroupPath),
            );
        }

        if ($parts[0] === 'max') {
            return CheckResult::skipped(self::NAME, 'Container cpu.max quota is unlimited (max).');
        }

        if (!ctype_digit($parts[0]) || (int) $parts[0] <= 0) {
            throw new InvalidCheckConfigException(
                sprintf('Malformed cgroup v2 cpu.max "%s" in "%s".', $cpuMaxRaw, $this->cgroupPath),
            );
        }

        $effectiveCores = ((int) $parts[0]) / ((int) $parts[1]);

        $cpuStatRaw = (string) @file_get_contents($cpuStatFile);
        if (preg_match('/^usage_usec\s+(\d+)$/m', $cpuStatRaw, $matches) !== 1) {
            throw new InvalidCheckConfigException(
                sprintf('Missing usage_usec in cgroup v2 cpu.stat in "%s".', $this->cgroupPath),
            );
        }

        $usageUsec = (int) $matches[1];
        $nowNs = $this->monotonicClockNs !== null ? (int) ($this->monotonicClockNs)() : hrtime(true);

        $prev = $this->readState();
        if (
            $prev === null
            || $nowNs <= $prev['time_ns']
            || $usageUsec < $prev['usage_usec']
        ) {
            $this->writeStateAtomic($nowNs, $usageUsec, null);

            return CheckResult::healthy(
                self::NAME,
                'Initial CPU baseline sample recorded.',
                [
                    'effective_cores' => round($effectiveCores, 4),
                    'max_ratio' => $this->maxRatio,
                ],
            );
        }

        $deltaWallNs = $nowNs - $prev['time_ns'];
        if ($deltaWallNs < ($this->minWindowMs * 1_000_000)) {
            $prevRatio = $prev['last_ratio'];
            if ($prevRatio !== null) {
                $metrics = [
                    'usage_ratio' => round($prevRatio, 4),
                    'effective_cores' => round($effectiveCores, 4),
                    'max_ratio' => $this->maxRatio,
                    'cached' => true,
                ];

                if ($prevRatio >= $this->maxRatio) {
                    return CheckResult::unhealthy(
                        self::NAME,
                        sprintf('Container CPU utilization ratio %.4f reached threshold %.4f (cached within window).', $prevRatio, $this->maxRatio),
                        $metrics,
                    );
                }

                return CheckResult::healthy(
                    self::NAME,
                    'Reusing previous CPU sample within minimum window.',
                    $metrics,
                );
            }

            return CheckResult::healthy(
                self::NAME,
                'Awaiting minimum CPU sample window.',
                [
                    'effective_cores' => round($effectiveCores, 4),
                    'max_ratio' => $this->maxRatio,
                    'cached' => true,
                ],
            );
        }

        $deltaWallUsec = $deltaWallNs / 1000.0;
        $deltaUsageUsec = $usageUsec - $prev['usage_usec'];
        $ratio = $deltaUsageUsec / ($deltaWallUsec * $effectiveCores);

        $this->writeStateAtomic($nowNs, $usageUsec, $ratio);

        $metrics = [
            'usage_ratio' => round($ratio, 4),
            'effective_cores' => round($effectiveCores, 4),
            'window_ms' => round($deltaWallNs / 1_000_000, 2),
            'max_ratio' => $this->maxRatio,
            'cached' => false,
        ];

        if ($ratio >= $this->maxRatio) {
            return CheckResult::unhealthy(
                self::NAME,
                sprintf('Container CPU utilization ratio %.4f reached threshold %.4f.', $ratio, $this->maxRatio),
                $metrics,
            );
        }

        return CheckResult::healthy(self::NAME, metrics: $metrics);
    }

    /**
     * @return array{time_ns: int, usage_usec: int, last_ratio: float|null}|null
     */
    private function readState(): ?array
    {
        if (!is_file($this->stateFile) || !is_readable($this->stateFile)) {
            return null;
        }

        $raw = @file_get_contents($this->stateFile);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (
            !is_array($decoded)
            || !isset($decoded['time_ns'], $decoded['usage_usec'])
            || !is_int($decoded['time_ns'])
            || !is_int($decoded['usage_usec'])
        ) {
            return null;
        }

        $lastRatio = null;
        if (array_key_exists('last_ratio', $decoded) && $decoded['last_ratio'] !== null) {
            if (!is_int($decoded['last_ratio']) && !is_float($decoded['last_ratio'])) {
                return null;
            }
            $lastRatio = (float) $decoded['last_ratio'];
        }

        return [
            'time_ns' => $decoded['time_ns'],
            'usage_usec' => $decoded['usage_usec'],
            'last_ratio' => $lastRatio,
        ];
    }

    private function writeStateAtomic(int $timeNs, int $usageUsec, ?float $lastRatio): void
    {
        $payload = json_encode([
            'time_ns' => $timeNs,
            'usage_usec' => $usageUsec,
            'last_ratio' => $lastRatio,
        ]);
        if (!is_string($payload)) {
            return;
        }

        $tmpFile = $this->stateFile . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpFile, $payload, LOCK_EX) === false) {
            return;
        }

        if (!@rename($tmpFile, $this->stateFile)) {
            @unlink($tmpFile);
        }
    }
}
