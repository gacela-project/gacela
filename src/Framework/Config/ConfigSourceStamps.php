<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use function clearstatcache;
use function explode;
use function implode;
use function stat;

/**
 * What a merged config was read from: enough facts about each path to tell,
 * without globbing, that a file was edited, added or removed since.
 *
 * The inode is included because editors save by renaming a new file over the old
 * one, so it changes even when mtime and size do not.
 *
 * @internal
 */
final class ConfigSourceStamps
{
    /**
     * @param list<string> $paths files and directories; a missing path is stamped too
     *
     * @return array<string,string>
     */
    public static function of(array $paths): array
    {
        $stamps = [];

        foreach ($paths as $path) {
            $stamps[$path] = self::stampOf($path);
        }

        return $stamps;
    }

    /**
     * @param array<string,string> $stamps
     */
    public static function areCurrent(array $stamps): bool
    {
        // PHP remembers the last stat it made, which may be from before the edit.
        // Without `true`, the realpath cache is left alone.
        clearstatcache();

        foreach ($stamps as $path => $stamp) {
            if (self::stampOf($path) !== $stamp) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a stamp could still miss a change. `stat()` gives whole seconds, so a
     * second change in the same second can leave the stamp equal.
     *
     * @param array<string,string> $stamps
     */
    public static function couldMissAChange(array $stamps, int $now): bool
    {
        foreach ($stamps as $stamp) {
            if ($stamp !== '' && (int) $stamp === $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * One string rather than an array, because it compiles much faster and OPcache
     * is off in most CLI runs. Not separated by a NUL byte, which `var_export()`
     * would write as a concatenation.
     *
     * @param array<string,string> $stamps
     */
    public static function pack(array $stamps): string
    {
        $lines = [];

        foreach ($stamps as $path => $stamp) {
            $lines[] = rawurlencode($path) . "\t" . $stamp;
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string,string>
     */
    public static function unpack(string $packed): array
    {
        $stamps = [];

        foreach (explode("\n", $packed) as $line) {
            [$path, $stamp] = explode("\t", $line, 2) + [1 => ''];
            $stamps[rawurldecode($path)] = $stamp;
        }

        return $stamps;
    }

    private static function stampOf(string $path): string
    {
        $stat = @stat($path);

        if ($stat === false) {
            return '';
        }

        return implode(':', [$stat['mtime'], $stat['size'], $stat['ino']]);
    }
}
