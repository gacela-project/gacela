# Caching

Gacela caches at three different levels. Each solves a different problem — they compose, they don't replace one another.

| Layer | What it caches | Where | Typical use |
|---|---|---|---|
| [Framework resolution](#layer-1--framework-resolution-cache) | Resolved facades, factories, configs, merged config | Memory or disk | Always on — pick the mode per environment |
| [Cacheable methods](#layer-2--cacheable-facade-methods) | Return values of facade methods | Memory (pluggable) | Expensive, deterministic reads |
| [Value primitives](#layer-3--value-primitives) | Arbitrary key → value data, optionally with a dependency graph | Disk | Your code needs its own cache (compilers, pipelines, parsed artefacts) |

## Layer 1 — Framework resolution cache

Gacela resolves classes by convention: `Facade` → `Factory` → `Provider` → `Config`. Those lookups walk namespaces and files, and the merged configuration is reassembled from every `config/*.php` file. All of it is memoised once per process, and can additionally be persisted to disk between runs.

- **In-memory** (default): `InMemoryCache` holds resolved class names for the life of the process.
- **On-disk**: `ClassNamePhpCache` persists resolved class names to `gacela-class-names-{appRootHash}-{bootstrapHash}.php` — the first hash keeps two apps sharing one cache dir apart, the second keeps two bootstraps of one app apart (different `projectNamespaces` or suffix types resolve differently, so each bootstrap reads and writes its own file). `CustomServicesPhpCache` persists to `gacela-custom-services-{appRootHash}.php` with no bootstrap hash: its entries derive from the caller's source alone. `MergedConfigCache` persists the merged configuration to `gacela-merged-config-v2-{appRootHash}[-{env}][-{dimensionsHash}].php`. A file without `-v2` was written before sources were recorded, is never read, and `cache:clear` removes it. Written by `cache:warm`, it is a deploy artifact: served without looking at the config files until the next `cache:warm` or `cache:clear`, so a hit costs one `require`. Written on a miss, as in development or a CLI tool that never runs `cache:warm`, it also stores the mtime, size and inode of every file it read and of each directory a config path globs, and is served only while those and the `addAppConfig()` declarations still match. An edited, added or removed config file rebuilds it on the next bootstrap, at about 1 µs per path. A source touched in the current second is not cached yet, because `stat()` cannot tell a second change in that same second. A configuration holding a closure, or an object without `__set_state()`, is never cached, since the file could not be loaded back: it is read from the config files on every bootstrap.
- **Container plans**: with the file cache on, the constructor plans Gacela's containers made are saved to `gacela-container-plans-{appRootHash}.php` when a process ends, if it planned any class the file did not have, and the next process starts from them instead of reflecting each constructor again. A warm application never writes it. It follows `enableFileCache()` and `setFileCache()`, not the `gacela-cache-enabled` config key, since it is read before the config files are. An entry whose class file changed since is dropped when the file is read, so a deploy without `cache:clear` plans those classes again rather than using a stale argument list. `cache:clear` deletes it.

  The cache holds values, not how they were computed. A config file that reads `getenv('DB_HOST')` is cached with the value it read, and a different `DB_HOST` on the next run is not seen until `cache:clear`: only file changes are checked, and a `cache:warm` file is not checked at all. Read a value that changes per process in the bootstrap closure instead, `$config->addAppConfigKeyValue('db.host', getenv('DB_HOST'))`, which applies on top of the cached values on every bootstrap and is never cached itself.

  Two settings adjust it. `$config->addConfigCacheWatch('src/Config/*.php')` adds files whose change rebuilds the cache though no config file did: for values your own code computes, such as a config class whose output is stored. A file path or a glob, relative to the app root or absolute anywhere (a global Composer install, or `phar://` inside a PHAR); a glob also counts files added or removed. A directory counts only files added or removed directly in it, not edits to them, so name the files. `$config->enableVerifiedConfigCacheWarm()` makes `cache:warm` write the checked kind instead of the trusted one, for a tool whose users warm while they still edit config. It costs a `stat` per source on each bootstrap.

Finding the class is half the work; building it is the other half. Every module gets its own container, and without help each would reflect the classes they have in common — so they all share one constructor-plan cache, which is what keeps a tenth module's container from re-reflecting what the first nine already described. It lives for the process and costs nothing to have.

There is no on-disk equivalent switched on for you: persisting those plans was measured for 2.0 and the file costs more to load than the reflection it saves. The container's own `writeCompiledFactories()` / `useCompiledFactories()` are forwarded for an application that has measured its own case — see [the numbers](container-configuration.md#underlying-container-features-gacela-does-not-expose).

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

The default cache directory is `{appRoot}/.gacela/cache`, created with mode `0700`. Keep cache directories private to the application user. Cache files are created with mode `0600`. Cache reads refuse foreign-owned files, files writable by other users and files in non-sticky directories writable by other users. Discovered packages use `gacela-discovered-packages-{appRootHash}.php`, so applications sharing an explicit cache directory keep separate package lists.

A path given here is resolved **relative to the app root**, and a leading `/` does not escape it: `enableFileCache('/var/cache/gacela')` writes to `{appRoot}/var/cache/gacela`. To point the cache at a genuinely absolute path outside the project, use the `GACELA_CACHE_DIR` environment variable, which is read first and taken verbatim — also the handy way to reuse one image across environments.

The directory may be set in `gacela.php` or `gacela-{APP_ENV}.php` even when the bootstrap closure enables file caching. Package discovery and `cache:warm` use that same directory.

When a `gacela-{APP_ENV}.php` file exists, package discovery reads `vendor/composer/installed.json` on each bootstrap. It writes its declaration cache after that environment file has merged, when the list there is missing or out of date. This preserves access to package and project external services in the environment configuration. Boots without an environment file keep reading the declaration cache before discovery.

**One exception, on Windows**: a drive-letter path (`C:\cache`, `C:/cache`) is taken as given and does escape the app root, because rebasing it would produce `{appRoot}\C:\cache`, which names nothing. A path already inside the app root is likewise left alone on either platform. So `GACELA_CACHE_DIR` is the portable way to ask for a directory outside the project — the only spelling that means the same thing on both.

Typical wiring:

- **Development** — file cache **off**. Edits take effect immediately.
- **Production** — file cache **on**, directory baked into the image. Re-deploy to refresh.
- **Tests** — call `resetInMemoryCache()` between suites so resolution state doesn't bleed.

See also: [Opcache preload](opcache-preload.md) for getting PHP itself to cache Gacela's own source files, and [Production performance](production-performance.md) for the full production tuning checklist.

## Layer 2 — Cacheable facade methods

Cache the *result* of a facade method with the `#[Cacheable]` attribute and `$this->cached()`. Storage is `InMemoryCacheStorage` by default, which means entries die with the request on PHP-FPM; for cross-request caching swap in a shared backend (APCu, Redis, PSR-16) via `CacheableConfig::setStorage()`.

Full reference, including keys, invalidation, TTL overrides, and the storage contract: [Cacheable methods](cacheable-methods.md).

## Layer 3 — Value primitives

When *your code* needs a cache — compiled artefacts, parsed data, a build pipeline — use `Gacela\Framework\Cache\FileCache`: one atomically written file per key, per-entry TTLs, batched writes, and stats. When invalidating one entry should cascade to every entry derived from it, wrap it in `ScopedCache`, its dependency-aware decorator.

Full reference: [FileCache and ScopedCache](file-cache.md).

## Picking a layer

- Make Gacela's own resolution faster → Layer 1, `enableFileCache()`.
- Memoise a specific facade method → Layer 2, [`#[Cacheable]`](cacheable-methods.md).
- Cache arbitrary application data → Layer 3, [`FileCache`](file-cache.md).
- Same, but invalidation must cascade → Layer 3, [`ScopedCache`](file-cache.md#scopedcache--dependency-aware-decorator).
