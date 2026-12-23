<?php

declare(strict_types=1);

namespace Gacela\Framework\Cache;

use function clearstatcache;
use function is_dir;
use function is_writable;
use function mkdir;

/**
 * Answers whether a directory can hold cache files, creating it when missing.
 * The verdict is memoized per directory for the process lifetime.
 */
final class WritableDirectory
{
    /** @var array<string,bool> */
    private static array $usableByDir = [];

    public static function isUsable(string $directory): bool
    {
        return self::$usableByDir[$directory] ??= self::probe($directory);
    }

    /**
     * Creates a directory that is gone, and says whether it did. A deploy or a
     * test can remove it while the process runs, and the remembered verdict
     * would keep it from ever being created again.
     */
    public static function recreate(string $directory): bool
    {
        clearstatcache(true, $directory);
        if (is_dir($directory) || !self::probe($directory)) {
            // A failure is not remembered: what blocks the directory now can be
            // gone at the next write.
            return false;
        }

        return self::$usableByDir[$directory] = true;
    }

    /**
     * @internal
     */
    public static function resetCache(): void
    {
        self::$usableByDir = [];
    }

    private static function probe(string $directory): bool
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return false;
        }

        return is_writable($directory);
    }
}
