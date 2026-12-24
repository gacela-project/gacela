# Production Performance

The defaults suit development. In production, do these steps. The first two matter most.

## 1. Enable the file cache

It keeps the resolved class names and the merged configuration on disk:

```php
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;

Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
    $config->enableFileCache('var/cache/gacela'); // default is OFF; relative to the app root
    // Do NOT call resetInMemoryCache() in production — that is for tests.
});
```

The path is relative to the app root, also with a leading `/`. For a directory outside the project, see step 7. Leave the cache **off** in development. See [Caching](caching.md#layer-1--framework-resolution-cache).

## 2. Warm the cache at deploy

```bash
vendor/bin/gacela cache:warm      # add --attributes to pre-scan #[ServiceMap], #[Plugin], #[Tag] and #[AsListener]
vendor/bin/gacela cache:clear     # drop the caches (run before re-warming)
```

Run `cache:warm` after `composer install` and before the release gets traffic. It exits with `1` when a Factory, Config or Provider cannot be loaded, when a Facade has a syntax error, or when a cache file cannot be written. A Facade with a missing parent class is named and does not fail the run.

If several entrypoints bootstrap differently (other `projectNamespaces` or suffixes), run it once per entrypoint.

To make it faster, set the directories of your modules with `setAppModulePaths()`: see [where the CLI looks for modules](cli.md#where-these-commands-look-for-modules).

## 3. Preload the framework into opcache

Set `opcache.preload` to `resources/gacela-preload.php`. PHP then loads the framework once, when it starts, so **restart PHP-FPM after every deploy**. See [Opcache preload](opcache-preload.md).

## 4. Optimise the autoloader

```bash
composer install --no-dev --optimize-autoloader --classmap-authoritative
```

With `--classmap-authoritative`, Composer does not search the disk for a class that is not in its map. Leave it out if your application creates classes at runtime.

## 5. Disable unused event listeners

If listeners are registered that you do not need in production, turn them all off. Without listeners, events cost nothing, and you can skip this step.

```php
Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
    $config->enableFileCache('var/cache/gacela');
    $config->disableEventListeners();
});
```

See [Events](events.md).

## 6. Give `#[Cacheable]` a cross-request store

Only if you use `#[Cacheable]`. By default the values are gone after each PHP-FPM request. Set a shared backend (APCu, Redis, any PSR-16) with `CacheableConfig::setStorage()`: see [Cacheable methods](cacheable-methods.md#pluggable-storage-backend).

## 7. Externalise the cache directory (optional)

When one image serves several environments, set the directory per environment:

```bash
GACELA_CACHE_DIR=/var/cache/gacela-prod
```

It wins over the directory from the bootstrap.

## What none of this has to pay for

**The number of modules.** Bootstrapping costs the same with 10 modules as with 500. A module costs time only when a request uses it.

When a request is slow, look at what it does: `debug:module` shows what one module resolves, and the [profiler](profiling.md) shows where the time goes.

## Gacela in a command-line tool

A command-line tool starts a new PHP process for every command, so some of the advice changes.

**Turn on OPcache for the CLI, with a file cache.** A bootstrap takes about 3.5 ms without OPcache (PHP 8.5), and about 3.4 ms of that is PHP compiling some 70 classes:

```ini
; php.ini, or a file in PHP_INI_SCAN_DIR
opcache.enable_cli=1
opcache.file_cache=/home/you/.cache/your-tool/opcache
```

Set these in the ini. Starting PHP again with `-d` flags from your entry script costs more than it saves: about 40 ms per command on macOS.

**Skip step 3.** Preloading runs at every start of a process, so on every command.

**Give the tool its own cache directory.** The default, `{appRoot}/.gacela/cache`, may not be writable where the tool is installed. Use one per tool and version, such as `~/.cache/your-tool/<version>`, with `GACELA_CACHE_DIR`.

**Do not run `cache:warm` when users edit the config of the tool.** They would not see their changes. Without it, the cache [checks the config files](caching.md#when-the-merged-configuration-is-read-again) on each run.

**Build commands lazily.** Symfony Console builds every command you register, on `--version` too. Register factories instead, and use Gacela inside `execute()`:

```php
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;

$application->setCommandLoader(new FactoryCommandLoader([
    'build' => static fn (): Command => new BuildCommand(),
    'run' => static fn (): Command => new RunCommand(),
]));
```

## Checklist

| Step | Lever | Reference |
|---|---|---|
| 1 | `enableFileCache('var/cache/gacela')` | [Caching](caching.md) |
| 2 | `vendor/bin/gacela cache:warm` at deploy | [Caching](caching.md) |
| 3 | `opcache.preload` + FPM restart on deploy | [Opcache preload](opcache-preload.md) |
| 4 | `composer install --no-dev --optimize-autoloader --classmap-authoritative` | — |
| 5 | `disableEventListeners()` if unused | [Events](events.md) |
| 6 | `CacheableConfig::setStorage()` (APCu/Redis) | [Cacheable methods](cacheable-methods.md) |
| 7 | `GACELA_CACHE_DIR` per environment | [Caching](caching.md#layer-1--framework-resolution-cache) |
