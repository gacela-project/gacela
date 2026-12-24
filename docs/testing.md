# Testing

The testing utilities live in `Gacela\Framework\Testing`. They need `phpunit/phpunit`, which Gacela only suggests.

## GacelaTestCase

Extend `GacelaTestCase` instead of PHPUnit's `TestCase` when a test bootstraps a Gacela application:

```php
use Gacela\Framework\Testing\GacelaTestCase;

final class CheckoutTest extends GacelaTestCase
{
    public function test_facade_resolves_payment_gateway(): void
    {
        $this->bootstrapGacelaWithConfig(__DIR__, ['retries' => 3]);

        (new CheckoutFacade())->pay();

        $this->assertServiceResolved(PaymentGateway::class);
    }
}
```

What it gives you:

- **Isolation.** Every `bootstrapGacela()` starts clean, and `tearDown()` drops everything Gacela kept. A test can bootstrap twice.
- **Config overrides.** `bootstrapGacelaWithConfig($dir, ['key' => 'value'])` for config values, `bootstrapGacela($dir, $configFn)` for anything else.
- **Recorded events.** The [framework's events](events.md) and [your own](events.md#your-own-events) can be asserted:

```php
$this->assertServiceResolved('checkout-gateway');       // ServiceResolvedEvent seen
$this->assertBindingRegistered(PaymentGateway::class);  // BindingRegisteredEvent seen
$this->assertEventDispatched(InvoiceIssued::class);     // any event, yours included

$events = $this->recordedGacelaEvents();                              // all of them
$resolved = $this->recordedGacelaEventsOf(ServiceResolvedEvent::class); // one type
```

Both match by inheritance, so a base class covers its family. To check the content of an event, read it from `recordedGacelaEventsOf()`: typed, in the order dispatched.

To test an assertion of your own, `failureMessageOf()` runs it and returns the message it failed with:

```php
$message = self::failureMessageOf(fn () => $this->assertInvoicePaid($invoice));
self::assertStringContainsString('INV-1', $message);
```

It catches only PHPUnit's own failures. Your exceptions pass through, and so does `markTestSkipped()`. An assertion that passes fails the test.

To use only the reset helpers in your own base class, use the [`ContainerFixture`](../src/Framework/Testing/ContainerFixture.php) trait.

### What else the trait gives you

```php
$dir = $this->containerTempDir();   // a new temp dir, removed when the process ends
```

**Each call gives a new directory**, so keep the return value. To remove them earlier, call `cleanupContainerTempDirs()`.

```php
$snapshot = $this->captureContainerState();
// ... a test that bootstraps differently, rebinds, or rewrites config
$this->restoreContainerState($snapshot);
```

The snapshot covers the resolved class names, the config values, the app root and the cache directory. It does **not** cover service instances, which are built again, or what the bootstrap closure registered: after a restore only `gacela.php` is read.

### Bootstrapping twice without either of them

A second `Gacela::bootstrap()` in one process keeps the Facades and Factories of the **first** one, with the services they built:

```php
Gacela::bootstrap($dir, static fn (GacelaConfig $c) => $c->addBinding(Clock::class, $frozenClock));
(new ReportFacade())->now();   // built with the frozen one, as expected

Gacela::bootstrap($dir, static fn (GacelaConfig $c) => $c->addBinding(Clock::class, $realClock));
(new ReportFacade())->now();   // still the frozen one
Gacela::get(Clock::class);     // the real one
```

Add `resetInMemoryCache()` to the closure to start clean:

```php
Gacela::bootstrap($dir, static function (GacelaConfig $config): void {
    $config->resetInMemoryCache();
    // …
});
```

`GacelaTestCase` and both framework bridges do this for you.

## Testing one module: `bootstrapModule()`

To test one module with its neighbours replaced:

```php
$this->bootstrapModule(__DIR__, InvoiceFacade::class, doubles: [
    BillingFacade::class => $this->createStub(BillingFacade::class),
    PaymentGatewayInterface::class => new FakeGateway(),
]);

$invoice = (new InvoiceFacade())->issue('acme-nl', 10_000);
```

**Only this module is discovered**, the directory of the Facade. `doctor`, `list:modules`, `debug:graph` and the [boundary assertions](#module-boundaries-in-a-test-method) answer about that module.

**Each double replaces its dependency wherever it comes from:**

| The double is | It becomes |
|---|---|
| an `AbstractFactory` / `AbstractConfig` / `AbstractProvider` instance | that pillar of the module whose **Facade** is the key, as with [`swapModule*()`](#replacing-another-module) |
| any other object, keyed by a class or interface | that service everywhere: in the container, in the constructors of the module's pillars, and as the resolved class, so a neighbour's Facade is replaced too |
| a `Closure` or a class-string, keyed by a class or interface | that service in the container and in the constructors of the module's pillars |
| anything but `null`, keyed by a **container id** | a replacement for that id wherever it is registered. A string, a number or a list is the value itself. The exact name of a class is built by the container; `static fn () => 'DateTime'` gives the string |

What a module's Provider registers under the same key is replaced too. A double of a `factory()` service is called for each read. Two things are not replaced: a contextual binding, `$container->when(...)->needs(...)->give(...)`, and a plugin stack that the Provider registers.

For any other configuration, pass a `GacelaConfig` closure:

```php
$this->bootstrapModule(__DIR__, InvoiceFacade::class,
    doubles: [BillingFacade::class => $billing],
    configFn: static fn (GacelaConfig $config) => $config->addExternalService('clock', $frozenClock),
);
```

Inside the module a double wins over `gacela.php`. Classes outside the module keep what `gacela.php` declares.

### A neighbour has to leave its Facade open

A **`final`** Facade cannot be doubled. Do not make it `final` when other modules replace it in their tests, or replace its **Factory** instead.

### What it checks, and what it cannot

A `ModuleDoubleException` is thrown for a double that is **not an instance of** its key, for `null` under a container id, and for a pillar whose key is not a Facade.

Not checked: whether the module uses the dependency at all. A double for something it never reads is accepted.

## Replacing another module

To replace a module even where the code writes `new BlogFacade()`, replace its **Factory**:

```php
$this->swapModuleFactory(BlogFacade::class, new class() extends AbstractFactory {
    public function createPostReader(): PostReader
    {
        return new InMemoryPostReader(['a post']);
    }
});

(new CheckoutFacade())->summary();  // reaches the double, not the real Blog
```

The double only needs the methods that the Facade under test calls. Extend `AbstractFactory`, because a `final` `BlogFactory` cannot be extended or doubled, and `make:module` generates `final` pillars.

When the real Factory is not `final`, you can extend it and override one method:

```php
$this->swapModuleFactory(BlogFacade::class, new class() extends BlogFactory {   // BlogFactory must not be final
    public function createPostReader(): PostReader
    {
        return new InMemoryPostReader(['a post']);
    }
});
```

- `swapModuleFactory()`, `swapModuleConfig()` and `swapModuleProvider()` all take the **Facade** class. Any other class throws a `ModuleDoubleException`.
- A swap also applies to a module that was already resolved in the same test. The last swap wins.
- `tearDown()` drops every swap.

## Module boundaries in a test method

The trait `Gacela\Console\Testing\ModuleAssertions` works in any test class. Bootstrap the application first:

```php
use Gacela\Console\Testing\ModuleAssertions;

final class InvoiceBoundaryTest extends TestCase
{
    use ModuleAssertions;

    public function test_invoice_reaches_billing_and_customer_and_nothing_else(): void
    {
        Gacela::bootstrap(__DIR__);

        self::assertModuleDependsOnlyOn(InvoiceFacade::class, [BillingFacade::class, CustomerFacade::class]);
        self::assertNoModuleCycles(__DIR__ . '/allowed-cycles.json');
        self::assertModuleRulesHold(__DIR__ . '/module-rules.json');
    }
}
```

- `assertModuleDependsOnlyOn()` takes the module (its Facade, any class in it, or its namespace) and the modules it may reach. A namespace may cover several modules. A module that is not found **fails** the test.
- `assertNoModuleCycles()` reads the same file as `debug:graph --check --allowed-cycles`. An entry without a real cycle fails too.
- `assertModuleRulesHold()` reads the same [`module-rules.json`](module-boundaries.md#declaring-which-modules-may-depend-on-which) as the CLI and the analysers.

A failure names the `use` statement behind the dependency:

```
"App\Invoice" may depend only on:
  - App\Customer

✗ App\Invoice -> App\Billing
    /app/src/Invoice/Domain/InvoiceIssuer.php:12  use App\Billing\BillingFacade;
```

The checks read `use` statements. A dependency without one, such as a fully qualified name in the code, is not seen.

## Scaffolding a testable module

```bash
vendor/bin/gacela make:module App/Greeting --template=service --with-tests
```

This generates the four pillars, a `Domain` service, and a test of the Facade in the module's `Tests/` directory. When a plain `phpunit` leaves that directory out, by the test suites in your configuration, the command says so: add `<directory>src</directory>` to a suite, or give the path to `vendor/bin/phpunit`.

## Anonymous global configuration

`Gacela::addGlobal($config, __FILE__)` registers an anonymous Config, Factory or Provider for the anonymous classes declared in that file. Without the second argument it uses the file of the caller.

The second argument is a file path, an object, a class name (both stand for the file that defines the class), or any other key. A different instance for the same key and pillar throws a `RuntimeException`. To replace a resolved class on purpose, use `Gacela::overrideExistingResolvedClass()`.
