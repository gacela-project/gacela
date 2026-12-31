<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Attribute;

use Gacela\Framework\Event\GacelaEventInterface;

use function sprintf;

/**
 * A `#[Cacheable]` method ran its callback because storage had no answer.
 *
 * Carries the duration of the callback, without the storage write, and the TTL
 * the result was stored under, so a listener can tell whether caching pays off.
 */
final class CacheableMissEvent implements GacelaEventInterface
{
    public function __construct(
        private readonly string $className,
        private readonly string $method,
        private readonly string $cacheKey,
        private readonly int $computeNanoseconds,
        private readonly int $ttl,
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

    /**
     * The duration of the callback in nanoseconds, as `hrtime()` reported it.
     */
    public function computeNanoseconds(): int
    {
        return $this->computeNanoseconds;
    }

    public function computeMilliseconds(): float
    {
        return (float)$this->computeNanoseconds / 1e6;
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    public function toString(): string
    {
        return sprintf(
            '%s {method:"%s::%s", key:"%s", computed_in:%.3fms, ttl:%d}',
            self::class,
            $this->className,
            $this->method,
            $this->cacheKey,
            $this->computeMilliseconds(),
            $this->ttl,
        );
    }
}
