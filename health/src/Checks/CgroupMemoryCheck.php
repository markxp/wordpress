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

    private readonly string $cgroupPath;

    public function __construct(
        private readonly float $maxRatio = 0.85,
        ?string $cgroupPath = null,
    ) {
        if (!is_finite($maxRatio) || ($maxRatio !== 0.0 && ($maxRatio <= 0.0 || $maxRatio > 1.0))) {
            throw new InvalidCheckConfigException('maxRatio must be 0.0 (disabled) or in (0.0, 1.0].');
        }

        $this->cgroupPath = CgroupV2Paths::resolve($cgroupPath);
    }

    public function check(): CheckResult
    {
        if ($this->maxRatio === 0.0) {
            return CheckResult::skipped(self::NAME, 'Check disabled via maxRatio=0.');
        }

        $maxFile = $this->cgroupPath . '/memory.max';
        $currentFile = $this->cgroupPath . '/memory.current';

        if (!is_file($maxFile) || !is_readable($maxFile) || !is_file($currentFile) || !is_readable($currentFile)) {
            return CheckResult::skipped(self::NAME, 'Linux cgroup v2 memory files are unavailable.');
        }

        $maxRaw = trim((string) @file_get_contents($maxFile));
        if ($maxRaw === 'max') {
            return CheckResult::skipped(self::NAME, 'Container memory.max is unlimited (max).');
        }

        $currentRaw = trim((string) @file_get_contents($currentFile));
        if (!ctype_digit($maxRaw) || !ctype_digit($currentRaw) || (int) $maxRaw <= 0) {
            return CheckResult::skipped(self::NAME, 'Unrecognized cgroup v2 memory file format.');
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
