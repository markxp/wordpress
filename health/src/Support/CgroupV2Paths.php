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
        ?string $cgroupMount = null,
        ?string $procCgroupFile = null,
    ): string {
        if ($cgroupPath !== null) {
            $resolved = self::validateAbsolutePath($cgroupPath, 'cgroupPath');
            if (!is_dir($resolved) || !is_readable($resolved)) {
                throw new InvalidCheckConfigException(
                    sprintf('Invalid cgroupPath "%s": directory does not exist or is not readable.', $resolved),
                );
            }

            return $resolved;
        }

        $mount = self::validateAbsolutePath($cgroupMount ?? '/sys/fs/cgroup', 'cgroupMount');
        $procFile = self::validateAbsolutePath($procCgroupFile ?? '/proc/self/cgroup', 'procCgroupFile');

        if (!is_dir($mount) || !is_readable($mount)) {
            throw new InvalidCheckConfigException(
                sprintf('Cgroup v2 mount "%s" does not exist or is not a readable directory.', $mount),
            );
        }

        if (!is_file($procFile) || !is_readable($procFile)) {
            throw new InvalidCheckConfigException(
                sprintf('Process cgroup file "%s" does not exist or is not readable.', $procFile),
            );
        }

        $contents = @file_get_contents($procFile);
        if (!is_string($contents)) {
            throw new InvalidCheckConfigException(
                sprintf('Failed to read process cgroup file "%s".', $procFile),
            );
        }

        $lines = array_values(array_filter(
            preg_split('/\r?\n/', $contents) ?: [],
            static fn (string $line): bool => $line !== '',
        ));

        if (count($lines) !== 1 || !str_starts_with($lines[0], '0::')) {
            throw new InvalidCheckConfigException(
                sprintf('Expected single unified cgroup v2 entry ("0::<path>") in "%s"; cgroup v1 or hybrid hierarchy is not supported.', $procFile),
            );
        }

        $subpath = self::validateAbsolutePath(substr($lines[0], 3), 'cgroup v2 slice path');
        $resolved = $subpath === '/' ? $mount : (($mount === '/' ? '' : $mount) . $subpath);

        if (!is_dir($resolved) || !is_readable($resolved)) {
            throw new InvalidCheckConfigException(
                sprintf('Resolved cgroup v2 slice directory "%s" does not exist or is not readable.', $resolved),
            );
        }

        return $resolved;
    }

    private static function validateAbsolutePath(string $path, string $name): string
    {
        if (
            $path === ''
            || $path !== trim($path)
            || !str_starts_with($path, '/')
            || str_contains($path, "\0")
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $path) === 1
        ) {
            throw new InvalidCheckConfigException(
                sprintf('Invalid %s "%s": expected a normalized absolute path without "..".', $name, $path),
            );
        }

        $normalized = rtrim($path, '/');

        return $normalized !== '' ? $normalized : '/';
    }
}
