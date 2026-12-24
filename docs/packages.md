# Shipping a Gacela package

A Composer package can configure a Gacela application by being installed. It names
its config file in its own `composer.json`:

```json
{
    "name": "acme/invoice-audit",
    "extra": {
        "gacela": {
            "config": "config/gacela.php"
        }
    }
}
```

The file returns what a project's `gacela.php` returns, a
`callable(GacelaConfig): void`:

```php
<?php // config/gacela.php, in the package

declare(strict_types=1);

use Acme\InvoiceAudit\AuditChannel;
use Gacela\Framework\Bootstrap\GacelaConfig;

return static function (GacelaConfig $config): void {
    $config->addPluginStack(NotificationChannelInterface::class, [AuditChannel::class]);
};
```

The application only installs it:

```bash
composer require acme/invoice-audit
```

## Read the security note first

**The config of a package is PHP code that runs inside `Gacela::bootstrap()`, with
everything your application can reach.** Installing the package is enough to run it,
as with a Laravel service provider.

To refuse a package, use `dontDiscover()`:

```php
// gacela.php, in the application
return static function (GacelaConfig $config): void {
    // Named packages: the file is never opened.
    $config->dontDiscover(['acme/legacy-invoicing']);

    // Everything, installed now or later: no package's file is opened at all.
    $config->dontDiscover(['*']);
};
```

Write it in the bootstrap closure or in `gacela.php`; the lists add up. **It has no
effect in `gacela-{APP_ENV}.php`**, which is read after the packages. `doctor`
reports one written there.

## What a package can contribute

Everything on `GacelaConfig`:

| | |
|---|---|
| bindings | `addBinding()`, `addFactory()`, `addLazy()`, `addProtected()`, `addAlias()` |
| extension points | `addPluginStack()`, `addHandlerRegistry()`, `tag()`, `extendService()`, `extendProviderService()` |
| behaviour at boot | `addPlugin()`, `registerSpecificListener()`, `registerGenericListener()` |
| declarations | `declareConfigSchema()`, `declareDtoSchema()`, `addResolvableType()`, `addSuffixType*()` |
| configuration values | a default in `declareConfigSchema()`, or `addAppConfigKeyValue()` |
| health | `addHealthCheck()` |

A class in the package's `autoload.psr-4` directories can also carry `#[Plugin]`,
`#[Tag]` or `#[AsListener]`. The package still needs `extra.gacela.config`, even if
that file configures nothing.

Do not use these in a package:

- **`addAppConfig()`**: its paths start at the *application* root. Declare the key
  with a default instead, which the application's config files override:
  `declareConfigSchema(['audit.enabled' => ConfigType::bool()->default(true)])`.
- **`setProjectNamespaces()` and `setAppModulePaths()`**: they describe the
  application, and would change where it finds its own modules.

A value set with `addAppConfigKeyValue()` is overridden only by `gacela.php` and
`gacela-{APP_ENV}.php`, not by the config files.

## Merge order

```
bootstrap closure  →  package 1  →  package 2  →  …  →  gacela.php  →  gacela-{APP_ENV}.php
```

**The project always has the last word**, because its own files are merged last. To
replace a default of a package, bind the same interface in `gacela.php`:

```php
$config->addBinding(AuditSinkInterface::class, OurOwnSink::class);
```

Packages are merged in Composer's installed order, and the later one wins. Do not
rely on that: nobody controls the order, and a `composer update` can change it.

For a list, such as a plugin stack, a tag or listeners, merged first means **first
in the list**. A package's channel runs before the application's own:

```
$ vendor/bin/gacela debug:container --stats
…
Discovered packages:
  1. acme/invoice-audit
     /app/vendor/acme/invoice-audit/config/gacela.php
     plugin stacks: NotificationChannelInterface => AuditChannel
```

## A broken declaration does not stop the boot

When the config file is missing, or does not return a `callable(GacelaConfig)`, the
application starts without it. `doctor` reports it:

```
$ vendor/bin/gacela doctor
⚠ discovered packages
    acme/invoice-audit declares /app/vendor/acme/invoice-audit/config/gacela.php, which file not found
    → fix the `extra.gacela.config` path in the package, or drop the key; …
```

It also reports a `dontDiscover()` entry that refuses nothing. An application root
without `vendor/composer/installed.json` discovers nothing.

## Seeing what a boot picked up

- `debug:container --stats` names each package, the file that ran and what it
  declared, and the refused ones. In `--json` these are `packages` and `optedOut`.
- `debug:events` lists the listeners of packages with all others.
- [`PackageConfigMergedEvent`](events.md) fires once per package, in merge order,
  after the whole configuration is ready:

```php
$config->registerSpecificListener(
    PackageConfigMergedEvent::class,
    static fn (PackageConfigMergedEvent $event) => $logger->info($event->toString()),
);
```

## What it costs

With the file cache on, the list of config files is cached until
`vendor/composer/installed.json` changes, so a `composer install` renews it. A
request then reads one small PHP file.

Without the cache, every bootstrap reads `installed.json`: about 0.1 ms for 138
packages when none of them configures Gacela, and 1.5 ms when one does. That is the
case with `setFileCache(false)`, and when a `gacela-{APP_ENV}.php` file exists,
because it may name another cache directory. `dontDiscover(['*'])` reads nothing.

## Checklist for a package author

1. Set `extra.gacela.config` in `composer.json` to a file that returns
   `callable(GacelaConfig): void`.
2. Put `gacela-project/gacela` in `require`. `doctor` checks this.
3. Publish your extension points as interfaces, and declare the stacks yourself:
   `addPluginStack(YourContract::class, [YourDefault::class])`. An application adds
   to the stack with the same call.
4. Bind defaults, and document which binding to override.
5. Only declare things in the config file. It runs in somebody else's process:
   read no configuration, use no network, write no files.
6. Say in your README that installing the package runs code at boot, and that
   `dontDiscover(['your/package'])` refuses it.

## See also

- [Getting started](getting-started.md) — the configuration surface a package shares with an application
- [Container configuration](container-configuration.md) — plugin stacks, handler registries, tags
- [Events](events.md) — `PackageConfigMergedEvent`, and the dispatch model a package's listener joins
- [CLI commands](cli.md) — `debug:container`, `doctor`
- [Reference application](reference-app.md) — two packages installed against it, one kept and one refused
