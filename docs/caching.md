# Caching

Gacela has three caches. You can use them together.

| Layer | What it caches | Where | Typical use |
|---|---|---|---|
| [Framework resolution](#layer-1--framework-resolution-cache) | Resolved facades, factories, configs, merged config | Memory or disk | Always on; you choose memory or disk |
| [Cacheable methods](#layer-2--cacheable-facade-methods) | Return values of facade methods | Memory (pluggable) | Expensive, deterministic reads |
| [Value primitives](#layer-3--value-primitives) | Arbitrary key → value data, optionally with a dependency graph | Disk | Your code needs its own cache (compilers, pipelines, parsed artefacts) |

## Layer 1 — Framework resolution cache

Gacela finds classes by their names and merges your config files. It keeps the result in memory for the process, and also on disk when the file cache is on.

Configure at bootstrap:

```php
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;

Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
    $config->enableFileCache();                  // use {appRoot}/.gacela/cache
    // $config->enableFileCache('var/cache');    // or pick one, relative to the app root
    // $config->setFileCache(false);             // explicitly off
    // $config->resetInMemoryCache();            // wipe static caches (tests)
});
```

### Where the files go

The default is `{appRoot}/.gacela/cache`. Keep the directory private to the user that runs the application: Gacela creates it with mode `0700` and its files with `0600`, and refuses to read files that another user owns or can write.

- A path in `enableFileCache()` is **relative to the app root**, also with a leading `/`: `enableFileCache('/var/cache/gacela')` writes to `{appRoot}/var/cache/gacela`. A path that is already inside the app root, such as `__DIR__ . '/var/cache'`, is kept, and so is a Windows path with a drive letter.
- For a directory outside the project, set the `GACELA_CACHE_DIR` environment variable. It wins over every other setting.
- `gacela.php` and `gacela-{APP_ENV}.php` may set the directory too.

| File | What it holds |
|---|---|
| `gacela-class-names-*.php` | resolved class names. One file per bootstrap, since other `projectNamespaces` or suffixes give other names |
| `gacela-custom-services-*.php` | accessors read from `#[ServiceMap]` and docblocks |
| `gacela-merged-config-v2-*.php` | the merged configuration |
| `gacela-membership-*.php` | the classes with `#[Plugin]`, `#[Tag]` and `#[AsListener]` |
| `gacela-discovered-packages-*.php` | the config files of the [installed packages](packages.md) |
| `gacela-container-plans-*.php` | the constructor parameters of the classes the containers built. Written when a process ends, if it met new classes. A class whose file changed is read again |

Two applications can share one directory. `cache:clear` deletes the files of the application it runs in.

### When the merged configuration is read again

It depends on who wrote the file:

- **`cache:warm`**: trusted until the next `cache:warm` or `cache:clear`. The config files are not looked at. This is for deploys.
- **A normal run**: checked on every bootstrap, at about 1 µs per file. An edited, added or removed config file rebuilds it. This is for development, and for CLI tools whose users edit their config.

`$config->enableVerifiedConfigCacheWarm()` makes `cache:warm` write the checked kind.

**Values from the environment are cached too.** A config file that reads `getenv('DB_HOST')` keeps the value it read until `cache:clear`. Set a value that changes per process in the bootstrap closure instead, which is never cached: `$config->addAppConfigKeyValue('db.host', getenv('DB_HOST'))`.

To rebuild the cache when other files change, such as a class that computes config values, name them: `$config->addConfigCacheWatch('src/Config/*.php')`. It takes a file or a glob. A directory counts only files added or removed in it.

A configuration with a closure, or with an object without `__set_state()`, is not cached. It is read on every bootstrap.

### Which setting where

- **Development**: file cache **off**. Edits take effect at once.
- **Production**: file cache **on**, and `cache:warm` when you deploy.
- **Tests**: call `resetInMemoryCache()`, or use [`GacelaTestCase`](testing.md).

For everything else that makes production fast, see [Production performance](production-performance.md).

## Layer 2 — Cacheable facade methods

Cache the *result* of a Facade method with `#[Cacheable]` and `$this->cached()`. By default the values are gone when the process ends. For a cache across requests, set a shared backend with `CacheableConfig::setStorage()`. See [Cacheable methods](cacheable-methods.md).

## Layer 3 — Value primitives

For data of your own, use `Gacela\Framework\Cache\FileCache`: one file per key, with a lifetime per entry. `ScopedCache` adds dependencies: when one entry is invalidated, so is everything derived from it. See [FileCache and ScopedCache](file-cache.md).

## Picking a layer

- Make Gacela itself faster: layer 1, `enableFileCache()`.
- Keep the result of a Facade method: layer 2, [`#[Cacheable]`](cacheable-methods.md).
- Cache data of your own: layer 3, [`FileCache`](file-cache.md), or [`ScopedCache`](file-cache.md#scopedcache--dependency-aware-decorator) when entries depend on each other.
