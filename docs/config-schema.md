# Config schema

Declare which configuration keys your application needs, with their types. A missing or misspelled key is then found by a command in CI, not by a request in production.

## Declaring one

```php
// gacela.php
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Config\Schema\ConfigType;

return static function (GacelaConfig $config): void {
    $config->declareConfigSchema([
        'db.dsn'   => ConfigType::string()->required(),
        'retries'  => ConfigType::int()->default(3),
        'features' => ConfigType::array()->required()->describe('feature flags, keyed by name'),
    ]);
};
```

Types: `string()`, `int()`, `float()`, `bool()`, `array()`.

- `required()`: the key must have a value after all files are merged.
- `default($value)`: used when no file has the key. A key with a default cannot be required.
- `describe($text)`: shown with the error.

A `float` accepts an `int`. Nothing else is converted: `'true'` is not a `bool`.

You can call `declareConfigSchema()` several times. The later declaration of a key wins.

## Where it is checked

These commands check it; a bootstrap does not:

```bash
vendor/bin/gacela validate:config   # non-zero when a declared key is unsatisfied
vendor/bin/gacela doctor            # the same, as one more check in the deploy gate
vendor/bin/gacela debug:config      # marks every key declared / undeclared / missing
```

## Checking on boot, locally

```php
$config->validateConfigSchemaOnBoot();
```

The bootstrap then throws a `ConfigException` that lists every problem. Use it in development. It is off by default.

Defaults are applied in both cases.

## Which files the keys come from

A key that only one environment sets is missing in the others, because [the base layer does not read the environment files](getting-started.md#the-base-layer-excludes-the-environment-files). `config/app-prod.php` is read only when `APP_ENV=prod`. If code reads such a key in every environment, declare it with a `default()`.

For the whole order of the files, see [config precedence](getting-started.md#config-precedence).

## See also

- [CLI commands](cli.md)
- [Container configuration](container-configuration.md)
- [Module health checks](module-health-checks.md)
