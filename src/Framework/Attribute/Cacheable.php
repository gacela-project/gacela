<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

use Attribute;

/**
 * Marks a facade method as cacheable with optional TTL.
 *
 * The facade must `use CacheableTrait` and the method body must delegate to
 * `$this->cached(fn () => ...)`.
 *
 * `{N}` in `key` is the Nth caller argument: `key: 'user:{0}'` uses the first
 * one. A key without placeholders is shared by all calls, whatever their
 * arguments. The stored key always starts with `Class::method::`, so two
 * classes never share an entry.
 *
 * ```php
 * use Gacela\Framework\Attribute\Cacheable;
 * use Gacela\Framework\Attribute\CacheableTrait;
 *
 * final class MyFacade
 * {
 *     use CacheableTrait;
 *
 *     #[Cacheable(ttl: 3600, key: 'user:{0}')]
 *     public function getUser(int $id): array
 *     {
 *         return $this->cached(fn (): array =>
 *             $this->getFactory()->createRepository()->find($id),
 *         );
 *     }
 * }
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Cacheable
{
    /**
     * @param int $ttl lifetime in seconds; 0 stores the result without expiry and a negative
     *                 value is already expired when written. May be overridden per-method via
     *                 CacheableConfig::setTtlOverrides(). See CacheStorageInterface::set()
     *                 for the contract every backend follows.
     * @param string|null $key custom key template (supports `{N}` placeholders); null = auto-generated from class::method::args
     */
    public function __construct(
        public readonly int $ttl = 3600,
        public readonly ?string $key = null,
    ) {
    }
}
