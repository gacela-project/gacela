# Getting a dependency

This page names **one main way for each goal**. Use it unless you have a specific reason not to. The [other ways](#the-other-paths-and-when-they-are-right) are at the bottom, with the case each one is for.

| I want to… | Use |
|---|---|
| reach another module | from an entry point: `ServiceResolverAwareTrait` + `#[ServiceMap]` + `$this->getFacade()`. From a Factory: `#[Provides]` + `getProvidedDependency()` |
| get a collaborator inside my own module | a `create*()` method on the Factory, or `make()` when autowiring pays |
| get an external / infrastructure service | `#[Provides]` in the Provider, or `addBinding()` for an interface |
| fill a **pillar's own constructor** | `addBinding()`, `when()->needs()->give()` or `loadDefinitions()` in `gacela.php` — see [into a pillar's constructor](#into-a-pillars-constructor) |
| collect several implementations | `addPluginStack()` when they share an interface, `tag()` when the set is unkeyed and untyped, `addHandlerRegistry()` when you look one up by key |
| read a config value | the typed getters on your `Config` |

## Reach another module

From an **entry-point class** (a Command, a Controller, anything outside the four pillars), use the trait and declare the pillar with `#[ServiceMap]`:

```php
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;

#[ServiceMap(method: 'getFacade', className: BillingFacade::class)]
final class SendInvoiceController
{
    use ServiceResolverAwareTrait;

    public function __invoke(): void
    {
        $this->getFacade()->sendInvoice();
    }
}
```

You need both. The trait provides `getFacade()`; the attribute names the class and gives the accessor its type in PHPStan and Psalm. Without the attribute, Gacela reads a `@method` docblock or your `use` statements, which is deprecated.

PhpStorm completes the accessor only from a `@method` docblock: see [typed pillar accessors](static-analysis.md#typed-pillar-accessors).

**From inside a Factory**, go through the module's own **Provider**:

```php
// Provider
public const BILLING_FACADE = 'BILLING_FACADE';

#[Provides(self::BILLING_FACADE)]
public function billingFacade(Container $container): BillingFacade
{
    return $container->getLocator()->getRequired(BillingFacade::class);
}

// Factory
public function createInvoiceSender(): InvoiceSender
{
    return new InvoiceSender($this->getProvidedDependency(Provider::BILLING_FACADE));
}
```

A `#[Provides]` method can receive the container through `Container`, `Gacela\Framework\Container\ContainerInterface`, or `Gacela\Container\ContainerInterface`.

PHPStan reports a Factory that calls `$this->getFacade()`. For completion of `getProvidedDependency()`, run `ide:meta`: see [IDE metadata](static-analysis.md#ide-metadata).

Cross-module access goes through the other module's **Facade**, never its Factory or internals. PHPStan and Psalm enforce this when you [set the namespace of your modules](module-boundaries.md#the-cross-module-rules).

## Get a collaborator inside my own module

Write a `create*()` method on your Factory:

```php
final class Factory extends AbstractFactory
{
    public function createInvoiceSender(): InvoiceSender
    {
        return new InvoiceSender($this->createPdfRenderer());
    }
}
```

When every argument can be found by its type, let the container do it with `make()`. It respects `#[Inject]`, `#[Singleton]` and `#[Factory]`, and needs no Provider:

```php
public function createInvoiceSender(): InvoiceSender
{
    return $this->make(InvoiceSender::class);
}
```

Use `create*()` when construction has decisions in it, `make()` when it does not.

A Facade reaches its own Factory with `$this->getFactory()`. The other accessors need a trait in the Facade:

| Root | What a Facade needs to have it |
|---|---|
| `getFactory()` | nothing — `AbstractFacade` declares it |
| `getConfig()` | `use ConfigResolverAwareTrait` |
| `getResolvedType('Kind')` | `use DeclaredTypeResolverAwareTrait` |
| `getProvider()` | `use ServiceResolverAwareTrait` + `#[ServiceMap(method: 'getProvider', className: BlogProvider::class)]` |

## Get an external / infrastructure service

Declare it in the module's Provider with `#[Provides]`:

```php
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

final class Provider extends AbstractProvider
{
    #[Provides(PaymentGateway::class)]
    public function paymentGateway(): PaymentGateway
    {
        return new StripeGateway();
    }
}
```

Read it back in the Factory with the class-string form, which is typed:

```php
$gateway = $this->getProvidedDependency(PaymentGateway::class);
```

To say "this interface means that implementation" for the whole app, use `addBinding()` in `gacela.php`. The container then applies it everywhere, `make()` included:

```php
$config->addBinding(PaymentGateway::class, StripeGateway::class);
```

### Into a pillar's constructor

A Facade, Factory, Config or Provider may have its own constructor. It is filled from the same `gacela.php`:

```php
final class NotificationFactory extends AbstractFactory
{
    public function __construct(
        private readonly RetryPolicyInterface $retryPolicy,
    ) {
    }
}
```

```php
// any of these fills it
$config->addBinding(RetryPolicyInterface::class, SingleAttemptPolicy::class);
$config->loadDefinitions([RetryPolicyInterface::class => ['singleton' => SingleAttemptPolicy::class]]);
$config->when(PaymentBuilder::class)->needs(RetryPolicyInterface::class)->give(ThreeAttemptPolicy::class);
```

The usual [resolution order](container-configuration.md#resolution-order) applies. A service under a name, such as `addFactory('clock', …)`, does not fill a constructor. Read it with `getProvidedDependency('clock')`.

`vendor/bin/gacela debug:modules --check` exits non-zero when a pillar constructor cannot be filled.

### What a miss looks like

`getProvidedDependency()` returns `null` for an id nothing provides, and raises a deprecation naming the Factory, the id and any registered id it resembles. In 3.0 it throws instead.

| what you pass | you get | reported |
|---|---|---|
| an id a Provider declares | the value | no |
| an id registered as `null` | `null` | no |
| a **misspelled** string id | `null` | yes |
| an unregistered **concrete** class | an autowired instance | no |
| an unregistered **interface** | `null` | yes |
| a class name that does not exist | `null` | yes |

For an optional dependency, register `null` in the Provider: `$container->set('id', null)`. That is never reported.

To catch a typo earlier, declare ids as **constants on the Provider** (`Provider::BILLING_FACADE`), and register them with **`#[Provides]`**. `vendor/bin/gacela debug:module App/Blog` lists the ids from the attribute, but not those from `$container->set()`.

### A provided method must not ask for its own id

The body of a `#[Provides]` method **builds** the service. If it reads its own id, it never ends:

```php
#[Provides(PaymentGateway::class)]
public function paymentGateway(Container $container): PaymentGateway
{
    return $container->get(PaymentGateway::class); // meant StripeGateway::class
}
```

Gacela reports this when the id is first read:

```
App\AppProvider::paymentGateway() is declared #[Provides(App\PaymentGateway::class)] and its
body resolves "App\PaymentGateway" from the container, so providing it starts by providing it.
```

A loop through a second id is reported too, with the whole chain. Reading a *different* provided id is fine.

## Collect several implementations

| You want | Use |
|---|---|
| the one implementation for a key | a handler registry: `addHandlerRegistry()` |
| all implementations of one interface, in order, typed and checked | a plugin stack: `addPluginStack()` |
| all members of a group without a common interface | a tag: `tag()` |

### Unkeyed — every implementation of something

Group the ids with `tag()` in `gacela.php`:

```php
$config->tag([NotEmptyValidator::class, EmailValidator::class], 'validators');
```

`tagged()` builds each member when it is read, in the order they were tagged. Use it in a Provider:

```php
final class Provider extends AbstractProvider
{
    public const VALIDATORS = 'CHECKOUT_VALIDATORS';

    #[Override]
    public function provideModuleDependencies(Container $container): void
    {
        $container->set(
            self::VALIDATORS,
            static fn (): array => [...$container->tagged('validators')],
        );
    }
}
```

A tag declared in `gacela.php` reaches **every** module. A module adds to it, for itself only, in its own Provider:

```php
#[Override]
public function provideModuleDependencies(Container $container): void
{
    $container->tag(CardValidator::class, 'validators');
    // tagged('validators') here now yields the app-wide ids plus CardValidator
}
```

**Joining by attribute.** A class can join a tag without being named in `gacela.php`:

```php
use Gacela\Framework\Attribute\Tag;

#[Tag('validators')]
final class PostcodeValidator implements Validator {}
```

It reaches every module. `tagged()` gives the ids from `gacela.php` first, then the attribute members by class name, then what the module's own Provider tagged. A class tagged twice appears once. Members are found and cached like [`#[Plugin]`](#typed--every-implementation-of-one-interface) classes.

### Keyed — the one implementation for this key

For a command bus or a message dispatcher, which pick a handler by a key:

```php
$config->addHandlerRegistry(HandlerRegistry::class, [
    'email' => EmailHandler::class,
    'sms' => SmsHandler::class,
]);
```

```php
$registry = $this->getProvidedDependency(HandlerRegistry::class);
$handler = $registry->get('email');
```

A handler is built when it is first asked for. An unknown key throws.

### Typed — every implementation of one interface

For an extension point: a module iterates the implementations of an interface without knowing who added them.

```php
$config->addPluginStack(InvoiceDecorator::class, [
    AddVatBreakdownDecorator::class,
    AddPaymentTermsDecorator::class,
]);
```

Read it in the Factory with `getPluginStack()`:

```php
final class InvoiceFactory extends AbstractFactory
{
    public function createRenderer(): InvoiceRenderer
    {
        return new InvoiceRenderer($this->getPluginStack(InvoiceDecorator::class));
    }
}
```

Calling `addPluginStack()` again for the same interface **appends**, so a package or an environment file can add to a stack. A class registered twice appears once.

Members are built on the first read and kept. A class that does not implement the interface fails on that read, with the class and the stack in the message.

**Joining by attribute.** A class can join a declared stack without being named in `gacela.php`:

```php
use Gacela\Framework\Attribute\Plugin;

#[Plugin(InvoiceDecorator::class, priority: 10)]
final class AddQrCodeDecorator implements InvoiceDecorator {}
```

Declared members come first, in declaration order. Attribute members follow, highest `priority` first, then by class name. The stack must be declared, empty if the attributes fill it: `addPluginStack(InvoiceDecorator::class, [])`.

**Where attribute members are found.** Gacela reads classes under the application's module paths that are inside `projectNamespaces`, plus the psr-4 directories of each [discovered package](packages.md) inside its own namespaces. It does not read the rest of `vendor/`.

**When.** Once per process, the first time a stack is read. With [file caching](caching.md) on, the result is kept in a file, written by `cache:warm --attributes` or by the first scan: a new `#[Plugin]` class then needs `cache:clear`. With it off, each process scans, which takes a few milliseconds for a handful of modules. `doctor` reports scanning outside `APP_ENV=dev|local|test`.

`debug:plugins` lists every stack and tag member with where it was declared.

## Read a config value

The typed getters are `protected`. Your `Config` class uses them and gives the module methods with a clear name:

```php
final class Config extends AbstractConfig
{
    public function retryAttempts(): int
    {
        return $this->getInt('billing.retry-attempts', 3);
    }
}
```

`getString()`, `getInt()`, `getFloat()`, `getBool()`, `getArray()` and the untyped `get()` are available.

## Resolve a kind of my own

Gacela resolves four kinds by suffix: Facade, Factory, Config and Provider. Declare a fifth like this:

```php
// gacela.php
$config->addResolvableType('Exporter', AbstractExporter::class, ['Exporter', 'Feed']);
```

Gacela then looks for `Report\ReportExporter`, `Report\Exporter`, and the same two for `Feed`. Without the third argument, the suffix is the kind's own name.

Read the resolved class with the trait:

```php
use Gacela\Framework\DeclaredTypeResolverAwareTrait;

final class ReportFactory extends AbstractFactory
{
    use DeclaredTypeResolverAwareTrait;

    public function createExportedReport(): string
    {
        return $this->getResolvedType('Exporter')->export();
    }
}
```

Rules, checked at bootstrap:

- **A suffix belongs to one kind.** A suffix that another kind has is refused. The longest suffix wins, so a declared `ServiceProvider` beats `Provider`.
- **The base class or interface must exist.**

Only `ReportExporter` and `Exporter` are the module's Exporter. Another class that ends in the suffix, such as `CsvExporter`, is a class like any other.

Gacela does not search your code for classes that extend the base. To let PHPStan check it, register one more `SuffixExtendsRule`: see [static analysis](static-analysis.md#holding-a-declared-kind-to-its-base).

`addSuffixTypeFacade()` and its three siblings add a suffix to a pillar.

## Vary the wiring per entrypoint

A web request and a queue worker may need different wiring in the same module. Do not branch inside the Factory: `debug:module` cannot show that. Give the entrypoint its own **project namespaces**, which are searched before the module's own:

```php
// bin/worker.php
Gacela::bootstrap(dirname(__DIR__), static function (GacelaConfig $config): void {
    $config->setProjectNamespaces(['App\Worker']);
});
```

```
src/
├── Catalog/
│   ├── CatalogFacade.php
│   ├── CatalogFactory.php        synchronous writer
│   └── Domain/ProductWriter.php
└── Worker/
    └── Catalog/
        └── CatalogFactory.php    batching writer
```

Under the worker, `App\Worker\Catalog\CatalogFactory` now answers for `App\Catalog\CatalogFacade`. The web entrypoint does not change.

- **Override only what differs.** The variant extends the original class and overrides one method.
- **List order is search order.** `setProjectNamespaces(['App\Worker', 'App\Shared'])` tries `App\Worker`, then `App\Shared`, then the module's own namespace.
- **It covers every pillar Gacela resolves**, and any [kind you declared](#resolve-a-kind-of-my-own). `new CatalogFacade()` is not resolved, so it does not change.
- **Each bootstrap has its own cache file.** Run `cache:warm` once per entrypoint when you deploy: see [production performance](production-performance.md).

## The other paths, and when they are right

All of these are supported. Use one when its case is yours:

| Path | Reach for it when |
|---|---|
| `addBindingIf()` | shipping a plugin default an application may override |
| `addFactory('id', fn)` | you need a **new instance per resolution**, not a shared one |
| `addProtected('id', fn)` | the value *is* a closure and must not be invoked |
| `addAlias('short', Full::class)` | a long id needs a short name |
| `addLazy()` | construction is expensive and often unused |
| `extendService('id', fn)` | decorating a service registered elsewhere, **wherever** that id is registered — *replacing* what comes out |
| `extendProviderService(Provider::class, 'id', fn)` | decorating that id **only as one Provider registers it** — when two modules reuse an un-namespaced key, or when one module decorates a sibling's binding without shadowing the sibling's whole Provider |
| `afterResolving('id', fn)` | touching an instance after it is built without rebuilding it, e.g. a setter on every implementation of an interface |
| `when(X)->needs(Y)->give(Z)` | one consumer needs a different implementation than everyone else |
| `loadDefinitions([...])` / `loadDefinitions('file.json')` | the wiring is generated, shared between environments, or reviewed as a diff — see [container-configuration](container-configuration.md#definitions-as-data) |
| `addExternalService()` | handing a framework object (Symfony kernel, PSR container) to Gacela at bootstrap |
| `$container->get('id')` inside a Provider | wiring one provided service from another |
| `#[Singleton]` / `#[Factory]` on a class | declaring **lifetime**, which is a different question from lookup |

For why Gacela keeps all of them, see [RFC-0002](rfc/0002-dependency-paths-inventory.md) and [RFC-0003](rfc/0003-bootstrap-configuration-surface.md).
