<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use PhpParser\Node\Name;

use function is_string;
use function ltrim;

/**
 * The fully qualified name behind a name written in source.
 *
 * PHPStan rewrites names in place, so `toString()` is qualified. Psalm keeps the
 * source text and puts the qualified form in a `resolvedName` attribute: a string,
 * or a {@see Name} when php-parser's `NameResolver` wrote it.
 */
final class ResolvedName
{
    public static function of(Name $name): string
    {
        // A leading separator is legal and means the same class; module names
        // carry none, so it has to go whichever form the name arrived in.
        return ltrim(self::text($name->getAttribute('resolvedName')) ?? $name->toString(), '\\');
    }

    /**
     * A parameter and not a local variable: psalm reports every assignment of a mixed,
     * and rector strips the `@var mixed` that would answer it.
     */
    private static function text(mixed $resolved): ?string
    {
        if (is_string($resolved)) {
            return $resolved;
        }

        return $resolved instanceof Name ? $resolved->toString() : null;
    }
}
