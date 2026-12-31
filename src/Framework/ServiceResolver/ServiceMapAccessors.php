<?php

declare(strict_types=1);

namespace Gacela\Framework\ServiceResolver;

use ReflectionAttribute;
use ReflectionClass;

/**
 * Which pillar accessors a class declares, and the class each resolves to. The
 * runtime resolver and the PHPStan extension both use it, so they agree: the
 * first declaration of a method wins, and parents are not consulted, because
 * attributes do not inherit.
 *
 * @internal
 */
final class ServiceMapAccessors
{
    /** @var array<class-string, array<string, class-string|false>> */
    private static array $classNames = [];

    /**
     * The class one accessor resolves to, or null when this class declares no such
     * accessor. It stops at the one it was asked for, because this is the runtime's
     * cold-resolution path.
     *
     * @param ReflectionClass<object> $reflectionClass
     *
     * @return class-string|null
     */
    public static function classNameFor(ReflectionClass $reflectionClass, string $method): ?string
    {
        $className = self::$classNames[$reflectionClass->getName()][$method] ??= self::findClassNameFor($reflectionClass, $method) ?? false;

        return $className === false ? null : $className;
    }

    /**
     * Every accessor this class declares, in declaration order.
     *
     * @param ReflectionClass<object> $reflectionClass
     *
     * @return array<string, class-string> method name => resolved class
     */
    public static function declaredOn(ReflectionClass $reflectionClass): array
    {
        $accessors = [];

        foreach (self::serviceMapAttributes($reflectionClass) as $attribute) {
            $serviceMap = $attribute->newInstance();

            // First declaration wins, matching classNameFor().
            $accessors[$serviceMap->method] ??= $serviceMap->className;
        }

        return $accessors;
    }

    /**
     * @param ReflectionClass<object> $reflectionClass
     *
     * @return class-string|null
     */
    private static function findClassNameFor(ReflectionClass $reflectionClass, string $method): ?string
    {
        foreach (self::serviceMapAttributes($reflectionClass) as $attribute) {
            $serviceMap = $attribute->newInstance();

            if ($serviceMap->method === $method) {
                return $serviceMap->className;
            }
        }

        return null;
    }

    /**
     * Of this class only: neither getAttributes() nor the runtime walks parents.
     *
     * @param ReflectionClass<object> $reflectionClass
     *
     * @return list<ReflectionAttribute<ServiceMap>>
     */
    private static function serviceMapAttributes(ReflectionClass $reflectionClass): array
    {
        return $reflectionClass->getAttributes(ServiceMap::class, ReflectionAttribute::IS_INSTANCEOF);
    }
}
