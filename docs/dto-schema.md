# DTO schema

Declare the data a Facade returns once, and generate an immutable class from it. Unlike an array, it has types; unlike a class you write, a package and a project can both add to it.

```php
// gacela.php
use Gacela\Framework\Dto\Schema\DtoType;

$config->declareDtoSchema(App\Checkout\Order::class, [
    'reference'  => DtoType::string()->required(),
    'total'      => DtoType::int()->required()->describe('order total in cents'),
    'couponCode' => DtoType::string(),
    'currency'   => DtoType::string()->default('EUR'),
]);
```

```bash
vendor/bin/gacela dto:generate            # write the classes
vendor/bin/gacela dto:generate --dry-run  # report what would change, write nothing
vendor/bin/gacela dto:generate --check    # the same, and exit non-zero if anything would change
```

Commit the generated classes, and run `--check` in CI. It names each file that is out of date.

```php
$order = Order::fromArray(['reference' => 'ord-1187', 'total' => 4990]);

$order->getReference();   // 'ord-1187'
$order->getCouponCode();  // null — optional and never set
$order->getCurrency();    // 'EUR' — a declared default is not missing

$discounted = $order->withCouponCode('SUMMER10');
$order->getCouponCode();  // still null: with*() returns a new instance

Order::fromArray([])->getReference();
// MissingDtoPropertyException: "App\Checkout\Order::$reference" is required but was never set.
```

## Extending a shape you do not own

A package declares `Order`, and a project adds a property to it:

```php
// the package, through extendGacelaConfig()
$config->declareDtoSchema(App\Checkout\Order::class, [
    'reference' => DtoType::string()->required(),
]);

// gacela.php in the project — same class, one more property
$config->declareDtoSchema(App\Checkout\Order::class, [
    'giftMessage' => DtoType::string(),
]);
```

Both declarations produce **one** class carrying both properties.

You can add a property, but **changing one is refused at bootstrap**, because the package uses the same class. Only its `describe()` text may differ. The [config schema](config-schema.md) is different: there the later declaration wins.

## Where the files go

The file goes where the `autoload` `psr-4` of your `composer.json` looks for the class. With `"App\\": "src"`, `App\Checkout\Order` is written to `src/Checkout/Order.php`. Your autoloader, PHPStan, Psalm and your editor read it like any other class.

- A prefix with several directories uses the first one.
- A class that no `psr-4` prefix covers is reported, and the command exits non-zero. `psr-0` is not supported.
- A file that `dto:generate` did not write is left alone and reported. `--force` replaces it.

## Rules worth knowing

- **Do not edit the generated file.** The same declaration always gives the same file.
- **It has `#[PublicApi]`**, so other modules [may use it](module-boundaries.md#what-a-module-exports) without the Facade.
- **A property is required or has a default**, not both.
- **`toArray()` has every property with a value.** A default is a value: `currency` is `'EUR'` in the array even when nobody set it. `couponCode`, without a value, is left out. `fromArray($order->toArray())` gives an equal object.
- A PHP reserved word cannot be the class name, and a property cannot be named `this`.
- Nothing is generated at bootstrap, only by `dto:generate`.

## Not here yet

Nested shapes and lists are not supported. Use an `array` property for them. Rules about values, such as formats and ranges, are not part of the schema.
