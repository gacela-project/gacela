<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ClassLoading;

use Throwable;

use function sprintf;

final class ClassLoadFailures
{
    /** @var array<string, string> Survives framework resets because PHP cannot unload these failed declarations before the process ends. */
    private static array $definedFailures = [];

    public static function reasonFor(string $className): ?string
    {
        return self::$definedFailures[strtolower($className)] ?? null;
    }

    /**
     * Kept only when the file cannot run a second time, because it declared the
     * class or another one before it failed. Any other failure shows up again.
     */
    public static function capture(string $className, Throwable $error, string $realPath): void
    {
        if (class_exists($className, false)
            || interface_exists($className, false)
            || trait_exists($className, false)
            || !ScannedClass::canBeLoaded($className, $realPath)
        ) {
            self::$definedFailures[strtolower($className)] = self::describe($error);
        }
    }

    public static function describe(Throwable $error): string
    {
        return sprintf('%s in %s:%d', $error->getMessage(), $error->getFile(), $error->getLine());
    }
}
