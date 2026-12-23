# Cacheable Facade Methods

Cache the result of a facade method for a given TTL using the `#[Cacheable]` attribute and `CacheableTrait`.

## Quick start

```php
use Gacela\Framework\Attribute\Cacheable;
use Gacela\Framework\Attribute\CacheableTrait;
use Gacela\Framework\AbstractFacade;

final class CatalogFacade extends AbstractFacade
{
    use CacheableTrait;

    #[Cacheable(ttl: 3600)]
    public function getPopularProducts(): array
    {
        return $this->cached(fn (): array =>
            $this->getFactory()->createRepository()->fetchPopular(),
        );
    }
}
```

Subsequent calls within the TTL return the cached value without invoking the callback.

## How it works

`#[Cacheable]` is metadata only. The real caching happens inside `$this->cached(...)`, which:

Because it is metadata only, an attributed method that never reaches `cached()` is simply not cached — at runtime nothing says so, and the attribute sits directly above the body claiming otherwise. Both analysers report it as `gacela.cacheableWithoutCachedCall` (`GacelaCacheableWithoutCachedCall`), on by default. A method that hands off to a helper which calls `cached()` is accepted, since [that is a documented shape](#opting-out-of-backtrace).

1. Reads the attribute via reflection (memoized per `Class::method`).
2. Builds a cache key from the class, method, and arguments.
3. Returns the cached value on hit, or runs the callback and stores the result on miss.

The method name and arguments are inferred from the caller's stack frame via `debug_backtrace()`. You don't pass them — but you can, for performance or when calling from a helper (see [Opting out of backtrace](#opting-out-of-backtrace) below).

## Arguments shape the cache key

Calls with different arguments are cached separately.

```php
#[Cacheable(ttl: 600)]
public function findUser(int $id): User
{
    return $this->cached(fn (): User =>
        $this->getFactory()->createRepository()->find($id),
    );
}
```

```php
$facade->findUser(1); // runs callback, caches under key ending in "::1"
$facade->findUser(1); // cache hit
$facade->findUser(2); // runs callback, separate entry
```

Single `int` or `string` arguments become part of the key directly (`Facade::method::42`). Other types (arrays, objects, multiple args) fall back to `md5(serialize(...))`.

## Custom key templates

Use `key` with `{N}` placeholders to interpolate the Nth argument into the cache key — useful for readable keys in an external cache.

A template names an entry *within* the declaring class and method, never across them: what is stored is `Class::method::` followed by the interpolated template. Two classes writing the same template keep their own entries. Until 2.x this was not so — the template was the whole key, so `key: 'user:{0}'` in two facades shared one entry and the second to ask was served the first one's data.

```php
#[Cacheable(ttl: 3600, key: 'user:{0}')]
public function getUser(int $id): array
{
    return $this->cached(fn (): array =>
        $this->getFactory()->createRepository()->find($id),
    );
}
```

A bare string with no placeholders is args-agnostic — every call shares the same entry regardless of arguments. That's rarely what you want when the method takes parameters.

A placeholder the method has no argument for is the same thing in disguise: `{N}` interpolates `$args[N] ?? ''`, so `key: 'user:{5}'` on a one-argument method is the constant `user:` for every call. Both shapes are reported by `gacela.cacheableKeyIgnoresArguments`, which is on by default — see [static analysis](static-analysis.md). Only `{N}` is a placeholder, so `{id}` is copied through literally and is args-agnostic too.

## Clearing the cache

```php
// Clear all entries for a specific method (any args)
CatalogFacade::clearMethodCacheFor('getPopularProducts');

// Clear the WHOLE shared store — every facade, not just this one
CatalogFacade::clearMethodCache();
```

`clearMethodCache()` is called on a facade but is **not scoped to it**: it calls `clear()` on the shared storage, so on a backend shared with other facades — or with the rest of your application, if you wired APCu or Redis — it removes everything. Reach for `clearMethodCacheFor()` unless you genuinely mean "drop the entire cache".

`Gacela::resetCache()` does **not** reach a backend you registered with `CacheableConfig::setStorage()`. It is an in-memory reset, and clears only the default per-process storage. Calling `clearMethodCache()` yourself still clears whatever backend is registered — that is the difference between the two.

`clearMethodCacheFor()` matches on the exact `Class::method::` prefix. Passing `'get'` does **not** clear every method whose name starts with `get`.

It reaches an entry written under a custom `key:` template like any other, because those keys now carry the same prefix. Until 2.x they did not, so this call silently did nothing for exactly the methods that had customised their key.

## Pluggable storage backend

By default, cache lives in process memory via `InMemoryCacheStorage`. On PHP-FPM that means entries die with the request — fine for batch jobs and long-running workers, but effectively a no-op for typical web traffic.

Swap in any backend that implements `CacheStorageInterface` (e.g. APCu, Redis, a PSR-16 adapter):

```php
use Gacela\Framework\Attribute\CacheableConfig;

CacheableConfig::setStorage(new RedisCacheStorage($redis));
```

The interface is small:

```php
interface CacheStorageInterface
{
    public function has(string $key): bool;
    public function get(string $key, mixed $default = null): mixed;
    public function set(string $key, mixed $value, int $ttl): void;
    public function delete(string $key): void;
    public function clear(): void;
    public function deleteByPrefix(string $prefix): void;
}
```

Call `CacheableConfig::setStorage()` once at bootstrap. All facades using `CacheableTrait` share the same backend.

### The TTL contract a backend must implement

| `$ttl` | meaning |
|---|---|
| `> 0` | the entry expires that many seconds from now, or has no expiry if the timestamp exceeds the integer range |
| `0` | the entry is stored **without expiry** — not "expire immediately" |
| `< 0` | the entry is already expired when written, so no read returns it |

Zero is the case worth reading twice. `FileCache` has always treated it as "no expiry" and its own default TTL is `0`, so a backend that computes `time() + $ttl` unconditionally will store an entry that is expired before `set()` returns. Both built-in backends follow the table above.

## TTL overrides per method

Override the TTL declared on the attribute without changing code — useful for tuning hot paths per environment.

```php
CacheableConfig::setTtlOverrides([
    CatalogFacade::class . '::getPopularProducts' => 60,   // tighten in staging
    UserFacade::class . '::getUser' => 86400,              // loosen in prod
]);
```

The override applies on the next `set()`; existing entries keep their original expiry until evicted.

## Opting out of backtrace

Calls through helpers or closures use the nearest attributed method on the same object. Inferred arguments include that method's arguments followed by closure parameters and the callback's captured values, keeping callback iterations and their enclosing context separate. For a custom key template, include the callback parameters too, or pass `$method` and `$args` explicitly. If inferred callback inputs cannot be serialized, the callback runs uncached; pass explicit arguments to define a cacheable context.

`cached()` calls `debug_backtrace()` (limit 2) to infer the method name and arguments. The overhead is ~0.08 µs per call on a warm cache hit (`CacheableBench`) — negligible for typical "expensive" methods (DB, HTTP), where it is lost in the noise of the work being cached. Pass `$method` and `$args` explicitly when:

- **The method is hot and its work is cheap** — the recommended pattern for tight, frequently-hit lookups where every fraction of a microsecond counts.
- The method takes very large arguments (frame-construction cost scales with arg count).
- `cached()` is called from a private helper or a closure and you want to avoid the stack walk to the attributed method.

Pass both. With `__METHOD__` alone the arguments are read from the stack when the method itself makes the call, and the callback runs uncached when one of them cannot be serialized, such as a closure, a `PDO` connection or a `#[\SensitiveParameter]`. From a helper or a closure the arguments are unknown, and every call shares one entry.

```php
#[Cacheable(ttl: 3600)]
public function getUser(int $id): array
{
    return $this->cached(
        fn (): array => $this->getFactory()->createRepository()->find($id),
        __METHOD__,
        [$id],
    );
}
```

## Caching `null`

A method that returns `null` is cached correctly — repeated calls do **not** re-invoke the callback. `CacheableTrait` distinguishes "cached null" from "cache miss" via a sentinel, so `Optional`-style return types work as expected.

## Limitations

- **Per-process by default.** Entries in `InMemoryCacheStorage` do not survive the request on PHP-FPM. Use a shared backend (APCu, Redis) if you need cross-request caching.
- **Serialization.** The default key and miss detection rely on `serialize()` for non-scalar arguments. Arguments containing closures or resources cannot be serialized and will throw.
- **Memoized attribute metadata.** The `#[Cacheable]` attribute is reflected once per `Class::method` and cached for the lifetime of the process. Changing the attribute at runtime has no effect; change the code and redeploy.
