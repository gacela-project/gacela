<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

/**
 * Process-wide configuration for the #[Cacheable] feature.
 *
 * - Storage backend (defaults to in-memory per-process cache).
 * - Per-method TTL overrides, keyed by "Fully\Qualified\Class::method".
 *
 * Configure once at bootstrap; values are shared by every facade using CacheableTrait.
 */
final class CacheableConfig
{
    private static ?CacheStorageInterface $storage = null;

    /**
     * Whether the application registered the storage above. `Gacela::resetCache()`
     * must not clear such a backend: it is typically APCu or Redis, shared with the
     * rest of the application.
     */
    private static bool $storageIsUserSupplied = false;

    /** @var array<string,int> */
    private static array $ttlOverrides = [];

    public static function setStorage(CacheStorageInterface $storage): void
    {
        self::$storage = $storage;
        self::$storageIsUserSupplied = true;
    }

    /**
     * Clear the method cache only when it is the in-memory default. Call
     * `CacheableTrait::clearMethodCache()` to clear any backend.
     */
    public static function clearFrameworkOwnedStorage(): void
    {
        if (self::$storageIsUserSupplied) {
            return;
        }

        self::$storage?->clear();
    }

    public static function getStorage(): CacheStorageInterface
    {
        return self::$storage ??= new InMemoryCacheStorage();
    }

    /**
     * Whether the application registered a backend. `doctor` asks, because the
     * default dies with the process. Unlike `getStorage()`, this does not create the
     * default.
     */
    public static function hasUserSuppliedStorage(): bool
    {
        return self::$storageIsUserSupplied;
    }

    /**
     * @param array<string,int> $overrides map of "Class::method" => ttl in seconds, following
     *                                     the contract in {@see CacheStorageInterface::set()}:
     *                                     0 stores without expiry, negative is already expired
     */
    public static function setTtlOverrides(array $overrides): void
    {
        self::$ttlOverrides = $overrides;
    }

    public static function resolveTtl(string $classMethod, int $default): int
    {
        return self::$ttlOverrides[$classMethod] ?? $default;
    }

    public static function reset(): void
    {
        self::$storage = null;
        self::$storageIsUserSupplied = false;
        self::$ttlOverrides = [];
    }
}
