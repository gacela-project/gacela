<?php

declare(strict_types=1);

namespace Gacela\Framework;

use Gacela\Framework\ClassResolver\DeclaredType\DeclaredTypeResolver;

use function array_key_exists;

/**
 * Reach this module's class of a declared kind, the way
 * {@see ConfigResolverAwareTrait} reaches its Config. The kind is the argument;
 * a project that wants `getReader()` writes one method that calls this.
 */
trait DeclaredTypeResolverAwareTrait
{
    /** @var array<string, object|null> */
    private array $resolvedDeclaredTypes = [];

    public function getResolvedType(string $kind): ?object
    {
        if (!array_key_exists($kind, $this->resolvedDeclaredTypes)) {
            $this->resolvedDeclaredTypes[$kind] = (new DeclaredTypeResolver($kind))->resolve($this);
        }

        return $this->resolvedDeclaredTypes[$kind];
    }
}
