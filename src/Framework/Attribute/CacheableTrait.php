<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

use Closure;
use Gacela\Framework\Event\Attribute\CacheableHitEvent;
use Gacela\Framework\Event\Attribute\CacheableMissEvent;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;
use ReflectionFunction;
use ReflectionMethod;
use stdClass;
use Throwable;

use function array_values;
use function count;
use function debug_backtrace;
use function end;
use function explode;
use function function_exists;
use function hrtime;
use function is_int;
use function is_scalar;
use function is_string;
use function md5;
use function method_exists;
use function preg_replace_callback;
use function serialize;
use function sprintf;
use function str_contains;
use function strcasecmp;

/**
 * Enables #[Cacheable] support for facade methods.
 *
 * Usage:
 * ```php
 * use Gacela\Framework\Attribute\Cacheable;
 * use Gacela\Framework\Attribute\CacheableTrait;
 *
 * final class MyFacade
 * {
 *     use CacheableTrait;
 *
 *     #[Cacheable(ttl: 3600)]
 *     public function getExpensiveData(int $id): array
 *     {
 *         return $this->cached(fn (): array =>
 *             $this->getFactory()->createRepository()->fetchData($id),
 *         );
 *     }
 * }
 * ```
 *
 * The method name and arguments are inferred from the caller's stack frame;
 * the #[Cacheable] attribute supplies TTL and (optionally) a custom key template.
 *
 * For hot paths or very-large arguments, pass `$method` and `$args` explicitly
 * to skip the `debug_backtrace()` call:
 *
 * ```php
 * return $this->cached(fn () => ..., __METHOD__, [$id]);
 * ```
 *
 * In a helper, name the attributed method instead: `__METHOD__` is the helper
 * there, which has no attribute, so nothing is cached.
 */
trait CacheableTrait
{
    use EventDispatchingCapabilities;

    /** How far up a helper chain `cached()` looks for the `#[Cacheable]` method. */
    private const int CACHEABLE_CALLER_DEPTH = 9;

    /** @var array<string, Cacheable|false> */
    private static array $attributeCache = [];

    private static ?stdClass $cacheMissSentinel = null;

    /**
     * Clears the whole storage, not just this facade's entries, and does so
     * whether the backend is the in-memory default or one the application
     * registered. `Gacela::resetCache()` deliberately does not come through
     * here: it clears only the framework-owned default.
     */
    public static function clearMethodCache(): void
    {
        CacheableConfig::getStorage()->clear();
    }

    public static function clearMethodCacheFor(string $method): void
    {
        CacheableConfig::getStorage()->deleteByPrefix(sprintf('%s::%s::', static::class, $method));
    }

    /**
     * @template T
     *
     * @param Closure():T $callback
     * @param list<mixed>|null $args
     *
     * @return T
     */
    protected function cached(Closure $callback, ?string $method = null, ?array $args = null): mixed
    {
        $inferred = $method === null;
        $throughClosure = false;
        $argsGiven = $args !== null;
        if ($method === null) {
            $frame = debug_backtrace(0, 2)[1] ?? null;
            if ($frame === null) {
                return $callback();
            }

            $method = $frame['function'];
            /** @var list<mixed> $frameArgs */
            $frameArgs = $frame['args'] ?? [];
            $args ??= $frameArgs;
        } else {
            if (str_contains($method, '::')) {
                $parts = explode('::', $method);
                $method = end($parts);
            }

            $args ??= $this->argumentsOfCaller($method);
        }

        $attribute = $this->resolveCacheableAttribute($method);

        // Inferred from a helper with no attribute of its own: the static
        // analysis accepts that, so the method it answers for is the nearest
        // one of this object up the stack that has `#[Cacheable]`. Only looked
        // for here, so a hit on the common path pays nothing for it.
        if ($attribute === null && $inferred) {
            $frame = $this->cacheableMethodUpTheStack($callback);
            if ($frame !== null) {
                $method = $frame['function'];
                $throughClosure = $frame['closure'];
                if (!$argsGiven) {
                    $args = $frame['args'];
                }

                $attribute = $this->resolveCacheableAttribute($method);
            }
        }

        if ($attribute === null) {
            return $callback();
        }

        $storage = CacheableConfig::getStorage();
        try {
            $cacheKey = $this->buildCacheKey($method, $args, $attribute);
        } catch (Throwable $throwable) {
            // Arguments nobody chose to put in the key: the call was never told
            // that they have to be serializable.
            if ($argsGiven || ($inferred && !$throughClosure)) {
                throw $throwable;
            }

            return $callback();
        }

        $miss = self::$cacheMissSentinel ??= new stdClass();
        /** @var mixed $cached */
        $cached = $storage->get($cacheKey, $miss);
        if ($cached !== $miss) {
            if (self::shouldDispatch(CacheableHitEvent::class)) {
                self::dispatchEvent(new CacheableHitEvent(static::class, $method, $cacheKey));
            }

            /** @var T $hit */
            $hit = $cached;

            return $hit;
        }

        // Timed unconditionally: a miss runs the callback and writes to
        // storage, so one hrtime() beside that is noise -- and a sentinel for
        // the unobserved branch would be a value nothing ever reads.
        $startedAt = hrtime(true);

        $result = $callback();

        $ttl = CacheableConfig::resolveTtl(sprintf('%s::%s', static::class, $method), $attribute->ttl);
        $storage->set($cacheKey, $result, $ttl);

        if (self::shouldDispatch(CacheableMissEvent::class)) {
            self::dispatchEvent(new CacheableMissEvent(
                static::class,
                $method,
                $cacheKey,
                hrtime(true) - $startedAt,
                $ttl,
            ));
        }

        return $result;
    }

    /**
     * For `cached($callback, __METHOD__)`: without them, every call of a method
     * that takes arguments would share the entry of the first one. From a
     * helper or a closure the caller is not that method, and its arguments say
     * nothing about it.
     *
     * @return list<mixed>
     */
    private function argumentsOfCaller(string $method): array
    {
        $frame = debug_backtrace(0, 3)[2] ?? null;
        if ($frame === null || !$this->isTheSameMethod($frame['function'], $method)) {
            return [];
        }

        /** @var list<mixed> $args */
        $args = $frame['args'] ?? [];

        return $args;
    }

    /**
     * A trait method runs under the alias a class gives it, while `__METHOD__`
     * keeps the name the trait wrote.
     */
    private function isTheSameMethod(string $caller, string $method): bool
    {
        if (strcasecmp($caller, $method) === 0) {
            return true;
        }

        if (!method_exists($this, $caller) || !method_exists($this, $method)) {
            return false;
        }

        $running = new ReflectionMethod($this, $caller);
        $named = new ReflectionMethod($this, $method);

        return $running->getFileName() === $named->getFileName()
            && $running->getStartLine() === $named->getStartLine()
            && $running->getEndLine() === $named->getEndLine();
    }

    /**
     * @return array{function: string, args: list<mixed>, closure: bool}|null
     */
    private function cacheableMethodUpTheStack(Closure $callback): ?array
    {
        $closureArgs = [];
        $throughClosure = false;
        foreach ($this->cacheableCallerFrames() as $frame) {
            if (!method_exists($this, $frame['function'])) {
                $closureArgs = [...$frame['args'], ...$closureArgs];
                $throughClosure = true;
                continue;
            }

            if ($this->resolveCacheableAttribute($frame['function']) instanceof Cacheable) {
                $captured = $throughClosure ? array_values((new ReflectionFunction($callback))->getStaticVariables()) : [];

                return ['function' => $frame['function'], 'args' => [...$frame['args'], ...$closureArgs, ...$captured], 'closure' => $throughClosure];
            }
        }

        return null;
    }

    /**
     * @return iterable<array{function: string, args: list<mixed>}>
     */
    private function cacheableCallerFrames(): iterable
    {
        $frames = debug_backtrace(0, self::CACHEABLE_CALLER_DEPTH);
        for ($i = 3, $count = count($frames); $i < $count; ++$i) {
            $frame = $frames[$i];
            $class = $frame['class'] ?? null;
            if ($class === null && $this->isInternalFunction($frame['function'])) {
                continue;
            }

            if ($class === null || !$this instanceof $class) {
                return;
            }

            yield ['function' => $frame['function'], 'args' => $frame['args'] ?? []];
        }
    }

    private function isInternalFunction(string $function): bool
    {
        return function_exists($function) && (new ReflectionFunction($function))->isInternal();
    }

    private function resolveCacheableAttribute(string $method): ?Cacheable
    {
        $cacheKey = static::class . '::' . $method;
        if (!isset(self::$attributeCache[$cacheKey])) {
            if (!method_exists($this, $method)) {
                return null;
            }

            $attributes = (new ReflectionMethod($this, $method))->getAttributes(Cacheable::class);
            self::$attributeCache[$cacheKey] = $attributes === [] ? false : $attributes[0]->newInstance();
        }

        $entry = self::$attributeCache[$cacheKey];
        return $entry === false ? null : $entry;
    }

    /**
     * Every key is scoped to the class and method that produced it, custom or
     * not.
     *
     * A custom template used to be the whole key. Two classes writing the same
     * template -- `key: 'user:{0}'`, which is the one this attribute's own
     * docblock advertises -- therefore shared one entry, and the second one to
     * ask was served the first one's data. Nothing failed; the wrong object
     * simply came back.
     *
     * It also put those entries out of reach of `clearMethodCacheFor()`, which
     * deletes by the `Class::method::` prefix -- so the invalidation call that
     * exists for exactly this method did nothing, for exactly the methods that
     * had customised their key.
     *
     * A template that deliberately shares an entry across classes is no longer
     * possible. That is a feature worth asking for explicitly rather than
     * getting from two classes happening to spell a string the same way.
     *
     * @param list<mixed> $args
     */
    private function buildCacheKey(string $method, array $args, Cacheable $attribute): string
    {
        $scope = sprintf('%s::%s::', static::class, $method);

        if ($attribute->key !== null) {
            return $scope . $this->interpolateKey($attribute->key, $args);
        }

        return $scope . $this->hashArgs($args);
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private function hashArgs(array $args): string
    {
        if ($args === []) {
            return 'no-args';
        }

        if (count($args) === 1) {
            // A named argument of a variadic method has its name as the key.
            /** @var mixed $first */
            $first = $args[0] ?? null;
            if (is_int($first) || is_string($first)) {
                return (string) $first;
            }
        }

        return md5(serialize($args));
    }

    /**
     * Replace `{N}` placeholders in the key template with the Nth caller argument.
     *
     * @param list<mixed> $args
     */
    private function interpolateKey(string $template, array $args): string
    {
        return (string) preg_replace_callback(
            '/\{(\d+)\}/',
            static function (array $match) use ($args): string {
                $index = (int) $match[1];
                /** @var mixed $value */
                $value = $args[$index] ?? '';
                if ($value === null || is_scalar($value)) {
                    return (string) $value;
                }

                return md5(serialize($value));
            },
            $template,
        );
    }
}
