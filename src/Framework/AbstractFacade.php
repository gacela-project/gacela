<?php

declare(strict_types=1);

namespace Gacela\Framework;

use Gacela\Framework\Attribute\CacheableConfig;
use Gacela\Framework\Attribute\CacheableTrait;
use Gacela\Framework\ClassResolver\Factory\FactoryResolver;

/**
 * The only accessor a Facade has by default is {@see getFactory()}. Three more
 * come with a trait: `getConfig()` with `ConfigResolverAwareTrait`,
 * `getResolvedType()` with `DeclaredTypeResolverAwareTrait`, and `getProvider()`
 * with `ServiceResolverAwareTrait` plus a `#[ServiceMap]`.
 *
 * @template TFactory of AbstractFactory = AbstractFactory
 */
abstract class AbstractFacade
{
    use CacheableTrait;

    /** @var array<string, AbstractFactory> */
    private static array $factories = [];

    public static function resetCache(): void
    {
        self::resetFactories();

        // Not clearMethodCache(): that would also clear a backend the application
        // registered, on every Gacela::resetCache().
        CacheableConfig::clearFrameworkOwnedStorage();
    }

    /**
     * Drops the Factory instances, and with them every `singleton()` they
     * built, while what the class names resolved to stays known.
     *
     * @internal see {@see \Gacela\Framework\Gacela::resetRequestState()}
     */
    public static function resetFactories(): void
    {
        self::$factories = [];
    }

    /**
     * @return TFactory
     */
    public function getFactory(): AbstractFactory
    {
        $factory = self::$factories[static::class]
            ??= (new FactoryResolver())->resolve($this);

        /** @var TFactory $factory */
        return $factory;
    }
}
