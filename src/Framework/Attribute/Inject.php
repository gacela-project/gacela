<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

use Attribute;
use Gacela\Container\Attribute\Inject as ContainerInject;

/**
 * Marks a constructor parameter, property or setter for injection, optionally
 * naming the implementation to inject.
 *
 * ```php
 * use Gacela\Framework\Attribute\Inject;
 *
 * public function __construct(
 *     #[Inject] private readonly LoggerInterface $logger,
 *     #[Inject(RedisCache::class)] private readonly CacheInterface $cache,
 * ) {}
 * ```
 *
 * Behaves like the container's own attribute, which it extends, so either
 * import works.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD)]
final class Inject extends ContainerInject
{
}
