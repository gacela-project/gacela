<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Attribute;

use Gacela\Framework\Event\GacelaEventInterface;

use function sprintf;

/**
 * A `#[Cacheable]` method answered from storage without running its callback.
 * Together with {@see CacheableMissEvent} it gives the hit rate.
 */
final class CacheableHitEvent implements GacelaEventInterface
{
    public function __construct(
        private readonly string $className,
        private readonly string $method,
        private readonly string $cacheKey,
    ) {
    }

    public function className(): string
    {
        return $this->className;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function cacheKey(): string
    {
        return $this->cacheKey;
    }

    public function toString(): string
    {
        return sprintf(
            '%s {method:"%s::%s", key:"%s"}',
            self::class,
            $this->className,
            $this->method,
            $this->cacheKey,
        );
    }
}
