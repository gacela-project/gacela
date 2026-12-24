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

`$this->cached(...)` does the caching. It reads the attribute, builds a key from the class, the method and the arguments, and returns the stored value or runs the callback.

The attribute alone caches nothing. Both analysers report an attributed method that never reaches `cached()`, as `gacela.cacheableWithoutCachedCall`.

`cached()` finds the method and its arguments by itself. You can also [pass them](#opting-out-of-backtrace).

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

## Custom key templates

For readable keys in an external cache, use `key` with `{N}` for the Nth argument. The stored key is `Class::method::` followed by the template, so two classes never share an entry.

```php
#[Cacheable(ttl: 3600, key: 'user:{0}')]
public function getUser(int $id): array
{
    return $this->cached(fn (): array =>
        $this->getFactory()->createRepository()->find($id),
    );
}
```

A template that names no argument gives **one entry for all calls**: a string without a placeholder, `{id}` (only numbers work), or `{5}` on a method with one argument. Both analysers report it as `gacela.cacheableKeyIgnoresArguments`.

## Clearing the cache

```php
// Clear all entries for a specific method (any args)
CatalogFacade::clearMethodCacheFor('getPopularProducts');

// Clear the WHOLE shared store — every facade, not just this one
CatalogFacade::clearMethodCache();
```

- `clearMethodCache()` clears the **whole storage**. If you share Redis or APCu with other data, that goes too. Prefer `clearMethodCacheFor()`.
- `clearMethodCacheFor('get')` clears the method `get`, not every method that starts with it.
- `Gacela::resetCache()` clears only the default in-memory storage, not one you set.

## Pluggable storage backend

By default the values live in memory and are gone when the process ends. Under PHP-FPM that is after each request, so set a shared backend (APCu, Redis, a PSR-16 adapter) that implements `CacheStorageInterface`:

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

Call `setStorage()` once, at bootstrap. All Facades share the backend.

### The TTL contract a backend must implement

| `$ttl` | meaning |
|---|---|
| `> 0` | the entry expires that many seconds from now, or has no expiry if the timestamp exceeds the integer range |
| `0` | the entry never expires |
| `< 0` | the entry is already expired when written, so no read returns it |

So do not compute `time() + $ttl` for `0`.

## TTL overrides per method

Change a lifetime without changing the code, for example per environment:

```php
CacheableConfig::setTtlOverrides([
    CatalogFacade::class . '::getPopularProducts' => 60,   // tighten in staging
    UserFacade::class . '::getUser' => 86400,              // loosen in prod
]);
```

Entries that are already stored keep their old lifetime.

## Opting out of backtrace

`cached()` reads the method and its arguments from the call stack, which takes about 0.08 µs. Pass both yourself when:

- the method is called very often and its work is cheap;
- an argument is very large;
- an argument cannot be serialized, such as a closure or a `PDO` connection. `cached()` throws for it, so pass something else that identifies the call;
- a private helper or a closure calls `cached()`. The key then uses the nearest method with the attribute, its arguments, the parameters of the closure and the values the callback captures.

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

Always pass both. In a helper or a closure, write the name of the method that has the attribute: `__METHOD__` there names the helper or the closure, and nothing is cached. With the right name and no arguments, every call shares one entry.

## Caching `null`

`null` is cached like any other value.

## Limitations

- **In memory by default.** Under PHP-FPM, set a shared backend.
- **The attribute is read once per process.** To change a lifetime at runtime, use the overrides above.
