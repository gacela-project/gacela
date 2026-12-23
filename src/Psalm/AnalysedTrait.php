<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\AnalysedClassInterface;

/**
 * A trait, for the rules about what a source names. They ask for the name only,
 * and a trait extends and implements nothing.
 *
 * @internal
 */
final class AnalysedTrait implements AnalysedClassInterface
{
    public function __construct(
        private readonly string $name,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function extendsClass(string $parent): bool
    {
        return false;
    }

    public function interfaceNames(): array
    {
        return [];
    }

    public function interfaceHasMethod(string $interface, string $method): bool
    {
        return false;
    }
}
