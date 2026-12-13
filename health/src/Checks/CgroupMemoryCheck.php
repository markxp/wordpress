<?php

declare(strict_types=1);

namespace Health\Checks;

use Health\CheckInterface;
use Health\CheckResult;
use Health\InvalidCheckConfigException;
use Health\Support\CgroupV2Paths;

final class CgroupMemoryCheck implements CheckInterface
{
    public const NAME = 'cgroup_memory';

    private readonly float $maxRatio;

    private readonly string $cgroupPath;

    public function __construct(
        ?float $maxRatio = null,
        ?string $cgroupPath = null,
    ) {
        $ratio = $maxRatio ?? 0.85;
        if (!is_finite($ratio) || $ratio <= 0.0 || $ratio > 1.0) {
            throw new InvalidCheckConfigException('maxRatio must be in (0.0, 1.0].');
        }

        $this->maxRatio = $ratio;
        $this->cgroupPath = CgroupV2Paths::resolve($cgroupPath);

        $maxFile = $this->cgroupPath . '/memory.max';
        $currentFile = $this->cgroupPath . '/memory.current';
        if (!is_file($maxFile) || !is_readable($maxFile) || !is_file($currentFile) || !is_readable($currentFile)) {
            throw new InvalidCheckConfigException(
                sprintf('Cgroup v2 memory controller files (memory.max, memory.current) are missing or unreadable in "%s".', $this->cgroupPath),
            );
        }
    }

    public function check(): CheckResult
    {
        $maxFile = $this->cgroupPath . '/memory.max';
        $currentFile = $this->cgroupPath . '/memory.current';

        $maxRaw = trim((string) @file_get_contents($maxFile));
        if ($maxRaw === 'max') {
            return CheckResult::skipped(self::NAME, 'Container memory.max is unlimited (max).');
        }

        $currentRaw = trim((string) @file_get_contents($currentFile));
        if (!ctype_digit($maxRaw) || !ctype_digit($currentRaw) || (int) $maxRaw <= 0) {
            throw new InvalidCheckConfigException(
                sprintf('Malformed cgroup v2 memory values in "%s".', $this->cgroupPath),
            );
        }

        $inactiveFileBytes = 0;
        $statFile = $this->cgroupPath . '/memory.stat';
        if (is_file($statFile) && is_readable($statFile)) {
            $statContents = (string) @file_get_contents($statFile);
            if (preg_match('/^inactive_file\s+(\d+)$/m', $statContents, $matches) === 1) {
                $inactiveFileBytes = (int) $matches[1];
            }
        }

        $maxBytes = (int) $maxRaw;
        $currentBytes = (int) $currentRaw;
        $workingSetBytes = max(0, $currentBytes - $inactiveFileBytes);
        $ratio = $workingSetBytes / $maxBytes;

        $metrics = [
            'working_set_bytes' => $workingSetBytes,
            'current_bytes' => $currentBytes,
            'inactive_file_bytes' => $inactiveFileBytes,
            'max_bytes' => $maxBytes,
            'usage_ratio' => round($ratio, 4),
            'max_ratio' => $this->maxRatio,
        ];

        if ($ratio >= $this->maxRatio) {
            return CheckResult::unhealthy(
                self::NAME,
                sprintf('Container memory working-set ratio %.4f reached threshold %.4f.', $ratio, $this->maxRatio),
                $metrics,
            );
        }

        return CheckResult::healthy(self::NAME, metrics: $metrics);
    }
}
