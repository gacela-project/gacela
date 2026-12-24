# Getting Started

Add **Gacela** to a PHP project and build your first module.

## 1. Install

```bash
composer require gacela-project/gacela
composer require symfony/console
```

Only the `vendor/bin/gacela` commands need `symfony/console`.

Gacela finds your modules through Composer, so `composer.json` has to map a namespace to a directory. If yours does not, add this and run `composer dump-autoload`:

```json
"autoload": { "psr-4": { "App\\": "src/" } }
```

## 2. Create the `gacela.php` bootstrap file

`vendor/bin/gacela init` creates it. By hand:

```php
<?php
declare(strict_types=1);

use Gacela\Framework\Bootstrap\GacelaConfig;

return static function (GacelaConfig $config): void {
    $config->addAppConfig('config/*.php');
};
```

### Config precedence

When the same key appears in several places, later sources win:

1. files that match the pattern, such as `config/app.php`, [without the environment files](#the-base-layer-excludes-the-environment-files)
2. environment-suffixed files (`config/app-{APP_ENV}.php`, using the `APP_ENV` env var)
3. one file per declared [config dimension](#config-dimensions), each refining the one before it
4. the local file (second argument of `addAppConfig(...)`, usually `config/local.php`), for one machine
5. values set in code via `GacelaConfig::addAppConfigKeyValue(s)`

With several `addAppConfig()` calls, each layer spans all of them: every base file comes before any environment file, and every local file comes after both. Within one layer, a later call wins.

#### The base layer excludes the environment files

`config/*.php` also matches `config/app-prod.php`. Gacela does not read that file as a base file: a file named after another matched file, plus `-<something>`, belongs to an environment.

| File | Read |
|---|---|
| `config/app.php` | always |
| `config/app-prod.php` | when `APP_ENV=prod` |
| `config/app-prod-eu.php` | when `APP_ENV=prod` and the [dimension](#config-dimensions) `APP_REGION=eu` |
| `config/local.php` | always |

Without a `config/app.php`, a `config/app-prod.php` is an ordinary file and always read.

The rule looks only at names. A `config/app-extra.php` that is not an environment is excluded too: rename it, or give it its own `addAppConfig()`. `vendor/bin/gacela doctor` lists every file excluded this way.

Every bootstrap reads these files again. In production, turn on the file cache: see [production performance](production-performance.md).

### Config dimensions

To vary the configuration by region, tenant or brand as well, declare more variables:

```php
// gacela.php
$config->addConfigDimension('APP_REGION');
$config->addConfigDimension('APP_TENANT');
```

With `APP_ENV=prod APP_REGION=eu`, Gacela reads `config/app.php`, then `config/app-prod.php`, then `config/app-prod-eu.php`. Each file needs only the keys it changes.

- **The order of declaration is the order in the name:** `app-prod-eu-acme.php`, never `app-prod-acme-eu.php`.
- **An unset variable ends the chain.** Without `APP_REGION`, the tenant is not read.
- **Values** may contain letters, digits, `_`, `.` and `-`. Anything else is refused at bootstrap, for `APP_ENV` too.
- **`gacela.php` has no dimension files**, only `gacela-{APP_ENV}.php`.

Each combination has its own cache file, so warm each one when you deploy:

```bash
APP_REGION=eu vendor/bin/gacela cache:warm
APP_REGION=us vendor/bin/gacela cache:warm
```

## 3. Add your first module

```
src/
└── Hello
    ├── Facade.php
    ├── Factory.php
    └── Greeter.php
```

`src/Hello/Facade.php`
```php
<?php
declare(strict_types=1);

namespace App\Hello;

use Gacela\Framework\AbstractFacade;

final class Facade extends AbstractFacade
{
    public function sayHello(): string
    {
        return $this->getFactory()->createGreeter()->greet();
    }
}
```

`src/Hello/Factory.php`
```php
<?php
declare(strict_types=1);

namespace App\Hello;

use Gacela\Framework\AbstractFactory;

final class Factory extends AbstractFactory
{
    public function createGreeter(): Greeter
    {
        return $this->singleton(Greeter::class, fn () => new Greeter());
    }
}
```

`singleton()` keeps one instance per Factory.

### Config and Provider are optional pillars

A module needs a **Facade** and a **Factory**. Add the other two when you need them:

- **Config**: when the module reads configuration.
- **Provider**: when the module needs services from other modules or libraries.

To generate the two files above:

```bash
vendor/bin/gacela make:module App/Hello --minimal --short-name
```

Without `--short-name` you get `HelloFacade.php`, the form the rest of the docs use. `make:module App/Hello` generates all four pillars, and `--template=service` adds a `Domain` service.

`src/Hello/Greeter.php`
```php
<?php
declare(strict_types=1);

namespace App\Hello;

final class Greeter
{
    public function greet(): string
    {
        return 'Hello Gacela!';
    }
}
```

## 4. Bootstrap the application

```php
use Gacela\Framework\Gacela;

require __DIR__ . '/vendor/autoload.php';

Gacela::bootstrap(__DIR__);
```

Now you can use your facade:

```php
$hello = (new \App\Hello\Facade())->sayHello();
```

## Next steps

See the [official documentation](https://gacela-project.com/) and the [example repository](https://github.com/gacela-project/gacela-example) for more advanced usage.
