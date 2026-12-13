<?php

declare(strict_types=1);

namespace Health\Support;

use Health\InvalidCheckConfigException;

final class CgroupV2Paths
{
    /**
     * Resolve the Linux cgroup v2 directory for the current process or validate an explicit override.
     */
    public static function resolve(
        ?string $cgroupPath = null,
        string $cgroupMount = '/sys/fs/cgroup',
        string $procCgroupFile = '/proc/self/cgroup',
    ): string {
        if ($cgroupPath !== null) {
            $trimmed = trim($cgroupPath);
            if ($trimmed === '') {
                throw new InvalidCheckConfigException('cgroupPath must not be empty.');
            }

            $normalized = rtrim($trimmed, '/');

            return $normalized !== '' ? $normalized : '/';
        }

        $normalizedMount = rtrim(trim($cgroupMount), '/');
        $mount = $normalizedMount !== '' ? $normalizedMount : '/';

        if (is_file($procCgroupFile) && is_readable($procCgroupFile)) {
            $contents = @file_get_contents($procCgroupFile);
            if (is_string($contents)) {
                foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
                    if (!str_starts_with($line, '0::')) {
                        continue;
                    }

                    $subpath = trim(substr($line, 3));
                    if ($subpath !== '' && $subpath !== '/' && !str_contains($subpath, '..')) {
                        $candidate = ($mount === '/' ? '' : $mount) . '/' . ltrim($subpath, '/');
                        if (is_dir($candidate)) {
                            return $candidate;
                        }
                    }

                    break;
                }
            }
        }

        return $mount;
    }
}
