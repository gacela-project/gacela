<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\ClassNameFinder;

final class ClassValidator implements ClassValidatorInterface
{
    /** @var array<string,bool> */
    private static array $existsCache = [];

    /** @var array<string, true> by lower-case name */
    private static array $filesWithoutClass = [];

    public function isClassNameValid(string $className): bool
    {
        return self::$existsCache[$className] ?? (self::$existsCache[$className]
            = !isset(self::$filesWithoutClass[strtolower(ltrim($className, '\\'))]) && class_exists($className));
    }

    /**
     * The file named after the class ran, and declares other classes. Another
     * question would run it again, and PHP cannot recover from "Cannot redeclare
     * class". That holds until the process ends, so {@see resetCache()} keeps it.
     *
     * @internal for the console, whose searches run such files
     */
    public static function rememberFileWithoutClass(string $className): void
    {
        self::$filesWithoutClass[strtolower($className)] = true;
    }

    /**
     * Drops the memoized "this class does not exist" answers.
     *
     * A class that exists cannot stop existing within a process, so a positive
     * answer never goes stale and is kept. Clearing it too would re-run the
     * autoloader for every class on the next cold resolution: measured at
     * +20.07% on `FileCacheBench::bench_without_cache`, for no correctness gain.
     *
     * Only the negative answers can become wrong, which happens when a class
     * becomes loadable after it was first asked about.
     */
    public static function resetCache(): void
    {
        self::$existsCache = array_filter(self::$existsCache);
    }
}
