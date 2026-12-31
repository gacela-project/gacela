<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\GlobalInstance;

use Gacela\Framework\ClassResolver\CallerInstanceCache;
use Gacela\Framework\ClassResolver\ClassInfo;
use Gacela\Framework\ClassResolver\GlobalKey;
use Gacela\Framework\ClassResolver\ResolvableType;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use RuntimeException;

use function class_exists;
use function class_parents;
use function in_array;
use function is_string;
use function ltrim;
use function sprintf;
use function strrpos;
use function substr;

/**
 * @internal
 */
final class AnonymousGlobal
{
    /**
     * A Facade is deliberately absent: overriding one globally would replace
     * the module's whole public surface, which is what a module double is for.
     */
    private const ALLOWED_BUILT_IN_TYPES = [
        'Config',
        'Factory',
        'Provider',
    ];

    /** @var array<string,object> */
    private static array $cachedGlobalInstances = [];

    /** @var array<string,array<string,bool>> kind => class name => whether it extends the base class of that kind */
    private static array $extendsItsBase = [];

    /**
     * @internal
     */
    public static function resetCache(): void
    {
        if (self::$cachedGlobalInstances === []) {
            return;
        }

        self::$cachedGlobalInstances = [];
        CallerInstanceCache::reset();
    }

    /**
     * @template T
     *
     * @param class-string<T> $className
     *
     * @return ?T
     *
     * @internal so the Locator can access to the global instances before creating a new instance
     */
    public static function getByClassName(string $className)
    {
        $key = self::getGlobalKeyFromClassName($className);

        /** @var ?T $instance */
        $instance = self::getByKey($key); // @phpstan-ignore varTag.nativeType

        return $instance;
    }

    public static function getByKey(string $key): ?object
    {
        if (isset(self::$cachedGlobalInstances[$key])) {
            return self::$cachedGlobalInstances[$key];
        }

        $normalizedKey = '\\' . ltrim($key, '\\');

        return self::$cachedGlobalInstances[$normalizedKey] ?? null;
    }

    /**
     * Add an anonymous class as 'Config', 'Factory' or 'Provider' as a global resource
     * bound to the context that it's pass as first argument. It can be the string-key
     * (from a non-class/file context) or the class/object itself.
     */
    public static function addGlobal(object|string $context, object $resolvedClass): void
    {
        $contextName = self::extractContextNameFromContext($context);
        $parentClass = get_parent_class($resolvedClass);
        $type = is_string($parentClass)
            ? ResolvableType::fromClassName($parentClass)->resolvableType()
            : $contextName;

        self::validateTypeForAnonymousGlobalRegistration($type);
        $key = self::createCacheKey($contextName, $type);
        self::addCachedGlobalInstance($key, $resolvedClass);
    }

    public static function createCacheKey(string $contextName, string $type): string
    {
        return sprintf('\%s\%s\%s', ClassInfo::MODULE_NAME_ANONYMOUS, $contextName, $type);
    }

    public static function overrideExistingResolvedClass(string $className, object $resolvedClass): void
    {
        $key = self::getGlobalKeyFromClassName($className);
        if ((self::$cachedGlobalInstances[$key] ?? null) === $resolvedClass) {
            return;
        }

        self::$cachedGlobalInstances[$key] = $resolvedClass;
        CallerInstanceCache::reset();
    }

    private static function extractContextNameFromContext(object|string $context): string
    {
        if (is_string($context)) {
            return $context;
        }

        $callerClass = $context::class;
        /** @var non-empty-list<string> $callerClassParts */
        $callerClassParts = explode('\\', $callerClass);

        return end($callerClassParts);
    }

    /**
     * @return list<string>
     */
    private static function allowedTypes(): array
    {
        return [...self::ALLOWED_BUILT_IN_TYPES, ...ResolvableTypes::declaredKinds()];
    }

    private static function validateTypeForAnonymousGlobalRegistration(string $type): void
    {
        $allowed = self::allowedTypes();

        if (!in_array($type, $allowed, true)) {
            throw new RuntimeException(
                sprintf("Type '%s' not allowed. Valid types: ", $type) . implode(', ', $allowed),
            );
        }
    }

    private static function addCachedGlobalInstance(string $key, object $resolvedClass): void
    {
        $existing = self::$cachedGlobalInstances[$key] ?? null;
        if ($existing === $resolvedClass) {
            return;
        }

        if ($existing !== null) {
            throw new RuntimeException(sprintf(
                "Global key '%s' is already registered by '%s'; cannot register '%s'.",
                $key,
                $existing::class,
                $resolvedClass::class,
            ));
        }

        self::$cachedGlobalInstances[$key] = $resolvedClass;
        CallerInstanceCache::reset();
    }

    /**
     * A pillar is told by its base class, not its name. `PriceConfig` next to
     * `ShopConfig` is a class of its own unless it extends `AbstractConfig`, so
     * it keeps its own key: sharing one hands the double of either to both.
     */
    private static function getGlobalKeyFromClassName(string $className): string
    {
        $key = GlobalKey::fromClassName($className);
        $ownKey = '\\' . ltrim($className, '\\');
        $kind = substr($key, (int) strrpos($key, '\\') + 1);

        if ($key === $ownKey || !isset(ResolvableTypes::BUILT_IN[$kind])) {
            return $key;
        }

        if (!isset(self::$extendsItsBase[$kind][$className])) {
            if (!class_exists($className)) {
                return $key;
            }

            // Named, not imported: the four base classes depend on this one.
            self::$extendsItsBase[$kind][$className] = isset((class_parents($className) ?: [])['Gacela\\Framework\\Abstract' . $kind]);
        }

        return self::$extendsItsBase[$kind][$className] ? $key : $ownKey;
    }
}
