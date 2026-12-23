<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ClassLoading;

use ParseError;
use Throwable;

use function sprintf;

final class ClassLoadFailures
{
    /** @var array<string, string> Survives framework resets because PHP cannot unload these failed declarations before the process ends. */
    private static array $definedFailures = [];

    /** @var array<string, true> the ones among them that PHP could not parse, by the same key */
    private static array $syntaxErrors = [];

    private static bool $haveHappened = false;

    public static function reasonFor(string $className): ?string
    {
        return self::$definedFailures[strtolower($className)] ?? null;
    }

    public static function isSyntaxError(string $className): bool
    {
        return isset(self::$syntaxErrors[strtolower($className)]);
    }

    /**
     * Whether any class of a search has failed to load, so that a project where
     * none does need not be searched for them.
     */
    public static function haveHappened(): bool
    {
        return self::$haveHappened;
    }

    /**
     * Kept only when the file cannot run a second time, because it declared the
     * class or another one before it failed. Any other failure shows up again.
     */
    public static function capture(string $className, Throwable $error, string $realPath): void
    {
        self::$haveHappened = true;

        if (class_exists($className, false)
            || interface_exists($className, false)
            || trait_exists($className, false)
            || !ScannedClass::canBeLoaded($className, $realPath)
        ) {
            self::$definedFailures[strtolower($className)] = self::describe($error);
            if ($error instanceof ParseError) {
                self::$syntaxErrors[strtolower($className)] = true;
            }
        }
    }

    public static function describe(Throwable $error): string
    {
        return sprintf('%s in %s:%d', $error->getMessage(), $error->getFile(), $error->getLine());
    }
}
