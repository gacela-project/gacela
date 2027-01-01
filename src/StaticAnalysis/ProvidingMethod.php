<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use Closure;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\ProvidesScanner;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

use function in_array;
use function method_exists;
use function preg_match;
use function strcasecmp;
use function strrpos;
use function strtolower;
use function substr;

/**
 * The `#[Provides]` method behind `getProvidedDependency(Provider::SOME_ID)`, when its
 * return type is what the call returns. A wrong type is worse than `mixed`, so any doubt
 * gives null.
 */
final class ProvidingMethod
{
    /**
     * @param string $caller   the class that asks for the dependency
     * @param string $provider the class whose constant the call names
     */
    public static function nameFor(string $caller, string $provider, string $id): ?string
    {
        if (!self::isTheProviderOf($caller, $provider)) {
            return null;
        }

        $method = null;

        try {
            foreach (ProvidesScanner::entriesFor(new ReflectionClass($provider)) as $entry) {
                // The last one wins, as in the container.
                if ($entry['id'] === $id) {
                    $method = $entry['method'];
                }
            }
        } catch (Throwable) {
            return null;
        }

        if (!$method instanceof ReflectionMethod || !self::returnsWhatItDeclares($method)) {
            return null;
        }

        return $method->getName();
    }

    /**
     * The Provider that the Factory runs: `{Module}Provider` in its own namespace, or else
     * `Provider`. Another one may register the same id as another type.
     *
     * @phpstan-assert-if-true class-string $provider
     *
     * @psalm-assert-if-true class-string $provider
     */
    private static function isTheProviderOf(string $caller, string $provider): bool
    {
        $namespace = self::namespaceOf($caller);
        $prefixed = $namespace . '\\' . ShortName::of($namespace) . ResolvableTypes::PROVIDER;

        if ($namespace === '' || !self::isProvider($provider)) {
            return false;
        }

        return strcasecmp($provider, $prefixed) === 0
            || (strcasecmp($provider, $namespace . '\\' . ResolvableTypes::PROVIDER) === 0 && !self::isProvider($prefixed));
    }

    /**
     * @phpstan-assert-if-true class-string $class
     *
     * @psalm-assert-if-true class-string $class
     */
    private static function isProvider(string $class): bool
    {
        return LoadedClass::exists($class) && LoadedClass::isA($class, AbstractProvider::class);
    }

    private static function returnsWhatItDeclares(ReflectionMethod $method): bool
    {
        // A template has no value here: nobody passes the argument that decides it.
        if (preg_match('/@(?:phpstan-|psalm-)?template/', (string)$method->getDocComment()) === 1) {
            return false;
        }

        $type = $method->getReturnType();

        return !$type instanceof ReflectionType || !self::isVoidOrInvokable($type);
    }

    /**
     * The container calls an object with `__invoke()` from the second read on, and then
     * returns its result. A void method is a mistake in a caller, and null here.
     */
    private static function isVoidOrInvokable(ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $part) {
                if (self::isVoidOrInvokable($part)) {
                    return true;
                }
            }

            return false;
        }

        $name = $type instanceof ReflectionNamedType ? $type->getName() : '';

        return in_array(strtolower($name), ['void', 'never', 'callable', strtolower(Closure::class)], true)
            || (LoadedClass::exists($name) && method_exists($name, '__invoke'));
    }

    private static function namespaceOf(string $class): string
    {
        $end = strrpos($class, '\\');

        return $end === false ? '' : substr($class, 0, $end);
    }
}
