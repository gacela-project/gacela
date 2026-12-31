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
     * The file named after the class ran, and declares other classes. Asking again
     * would run it again and end in "Cannot redeclare class", which PHP cannot
     * recover from, so {@see resetCache()} keeps this.
     *
     * @internal for the console, whose searches run such files
     */
    public static function rememberFileWithoutClass(string $className): void
    {
        self::$filesWithoutClass[strtolower($className)] = true;
    }

    /**
     * Drops the memoized "this class does not exist" answers, which can become
     * wrong. The positive ones cannot, and clearing them would run the autoloader
     * again for every class.
     */
    public static function resetCache(): void
    {
        self::$existsCache = array_filter(self::$existsCache);
    }
}
