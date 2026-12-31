<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver;

use RuntimeException;

use function is_object;
use function sprintf;

/**
 * A method called on the empty `Factory` or `Config` a module gets when it
 * declares none. PHP's own error would name an anonymous class, and neither the
 * module nor the missing file.
 */
final class MissingPillarMethodException extends RuntimeException
{
    /**
     * @param object|class-string|null $caller the class that asked, when known, so the
     *                                         file already in its directory can be named
     */
    public static function onDefault(
        string $kind,
        string $moduleName,
        string $method,
        string $expectedClass,
        object|string|null $caller = null,
    ): self {
        $message = sprintf(
            "%s has no `%s`, so `%s()` has nowhere to be defined.\n"
            . 'Add `%s` (or check its filename matches its class name -- `gacela doctor` reports that too).',
            self::callerDescription($moduleName, $caller),
            $kind,
            $method,
            $expectedClass,
        );

        return new self($message . self::hintFor($caller, $kind, $expectedClass));
    }

    /**
     * @param object|class-string|null $caller
     */
    private static function callerDescription(string $moduleName, object|string|null $caller): string
    {
        $className = is_object($caller) ? $caller::class : ltrim($caller ?? '', '\\');
        if ($className !== '' && !str_contains($className, '\\')) {
            return sprintf('`%s` (which has no namespace)', $className);
        }

        return sprintf('Module `%s`', $moduleName);
    }

    /**
     * The file often exists under a wrong name, and then "Add `WalletFactory`" is
     * the wrong advice.
     *
     * @param object|class-string|null $caller
     */
    private static function hintFor(object|string|null $caller, string $kind, string $expectedClass): string
    {
        if ($caller === null) {
            return '';
        }

        $hints = ModuleDirectoryHint::findNear($caller, $kind, [$expectedClass]);
        if ($hints === []) {
            return '';
        }

        return "\nFound in the module directory:\n  - " . implode("\n  - ", $hints);
    }
}
