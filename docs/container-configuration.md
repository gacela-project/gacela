# Container Configuration

Configure your dependency injection container in `gacela.php`.

## Factory Services

Create a new instance on each container resolution (non-singleton).

```php
use Gacela\Framework\Bootstrap\GacelaConfig;

return static function (GacelaConfig $config): void {
    $config->addFactory('session', static fn() => new SessionHandler());
};
```

Every `$container->get('session')` returns a new instance, and so does `getProvidedDependency('session')` in a module Factory.

`Gacela::get()` and `Gacela::getRequired()` are different: they keep one instance per id, factory services included, until `Gacela::resetRequestState()`.

## Protected Services

Store closures without invoking them.

```php
return static function (GacelaConfig $config): void {
    $config->addProtected('db.factory', static fn() => new Database());
};

// Later:
$factory = $container->get('db.factory'); // Returns the closure
$db = $factory(); // Invoke when needed
```

Protected services cannot be extended via `extendService()`.

## Resolution Hooks

Run a callback against an instance as it is resolved, without rebuilding it.

```php
return static function (GacelaConfig $config): void {
    $config->afterResolving(
        LoggerAwareInterface::class,
        static fn (LoggerAwareInterface $service) => $service->setLogger($logger),
    );
};
```

**The id may be an interface.** The hook then runs for every implementation.

- Hooks run on `get()`, `getOrFail()` and `make()`, in registration order, in every module. They do not run for a class built as a constructor argument of another one.
- **A hook runs once per resolution, not once per instance.** For a shared service read three times it runs three times on the same object, so make it safe to repeat: `setLogger()` is, appending to a list is not.
- When a hook throws, the instance is dropped, and the next `get()` builds it again.

To *replace* what comes out, use `extendService()`. To only observe, use a [`ServiceResolvedEvent`](events.md) listener.

## Service Aliases

Give a service a second name. An alias may point to another alias; a loop is refused at bootstrap.

```php
return static function (GacelaConfig $config): void {
    $config->addBinding(LoggerInterface::class, FileLogger::class);
    $config->addAlias('logger', LoggerInterface::class);
};

// The same class and wiring, but not the same object: see the next section.
$container->get(LoggerInterface::class);
$container->get('logger');
```

## What is cached and what is not

A binding says *how* to build a service, so each read builds a new one, through `get()` and through `getProvidedDependency()`:

```php
$config->addBinding(LoggerInterface::class, FileLogger::class);

$container->get(LoggerInterface::class) === $container->get(LoggerInterface::class);   // false
```

These give one shared instance:

| | |
|---|---|
| `#[Singleton]` on the class | cached per container, and each module Factory keeps one |
| `$container->set($id, ...)` in a Provider | the resolved value is kept under that id |
| `addBinding($id, $object)` with an already-built object | there is nothing left to build |

Use `#[Singleton]` for a service that must be shared, such as one that holds a connection. See [class attributes](#class-attributes-singleton-factory-and-lazy).

## Which registration wins

When two registrations name the same id, this is what the container answers with. "Closure" is the `Gacela::bootstrap()` closure; `gacela.php` merges onto it.

| Registrations on one id | What you get |
|---|---|
| `addBinding()` in the closure and in `gacela.php` | the `gacela.php` one |
| `addLazy()` or `addFactory()` in the closure and in `gacela.php` | the `gacela.php` one |
| `addLazy()` or `addFactory()`, and `addBinding()` | the `addLazy()` or `addFactory()` one, whichever source declared each |
| `addBinding()`, `addLazy()`, `addFactory()` or a post-bootstrap `Container::set()`, and a module Provider that `set()`s the id | the Provider's value inside that module; the application container keeps its own |
| `extendService()`, and a module Provider that `set()`s the id | the Provider's value, extended |
| `extendService()` and `addLazy()` (or `addFactory()`), and a module Provider that `set()`s the id | inside that module, the Provider's value **unextended**; the extension applies to the application-level service only |
| `extendProviderService()` for that Provider, and any of the above | inside that module, the Provider's value, extended; the application container keeps its own |
| `extendService()` and `addBinding()` | the binding, **unextended**: it says which class to build and stores nothing to extend. A module whose Provider `set()`s the id gets the Provider's value, also unextended |
| `addPluginStack()` for an interface, and any registration of that interface | each by its own accessor: `get()` answers with the registration, `getPluginStack()` with the stack. `Container::set()` with another `PluginStack` object for the interface replaces the declared one, before it is first read. A closure that returns a stack, or one in `addLazy()`, is a registration like any other and does not |

In short: a registered service beats a binding, `gacela.php` beats the closure, and a module's Provider beats the application inside that module. Only `extendService()` and `extendProviderService()` reach into a module from the application.

`doctor` reports the two unextended cases under **service extensions**. To fix one, drop one of the two registrations, or use `addLazy()` in place of `addBinding()`.

## Conditional Bindings

`addBindingIf()` binds only when the key has no binding yet. A package uses it to ship a default that the application can override.

```php
// vendor/acme/clock/src/GacelaConfig.php — what the package ships
final class AcmeClockGacelaConfig
{
    public function __invoke(GacelaConfig $config): void
    {
        $config->addBindingIf(ClockInterface::class, SystemClock::class);
    }
}

// gacela.php — what the application writes
return static function (GacelaConfig $config): void {
    $config->addBinding(ClockInterface::class, FrozenClock::class);
    $config->extendGacelaConfig(AcmeClockGacelaConfig::class);
};

// Resolves to FrozenClock. Drop the addBinding() line and it resolves to SystemClock.
```

The order of the two lines does not matter: extending configs run after the whole closure.

**It sees only bindings from the same source.** A conditional binding in `gacela.php` still replaces one from the bootstrap closure, as `addBinding()` would:

```php
Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
    $config->addBinding(ClockInterface::class, FrozenClock::class);
});

// gacela.php
$config->addBindingIf(ClockInterface::class, SystemClock::class);

// Resolves to SystemClock
```

## Contextual Bindings

Provide different implementations based on which class is requesting a dependency.

```php
return static function (GacelaConfig $config): void {
    $config->when(UserController::class)
        ->needs(LoggerInterface::class)
        ->give(FileLogger::class);

    $config->when(AdminController::class)
        ->needs(LoggerInterface::class)
        ->give(DatabaseLogger::class);
};
```

`when()` also takes a list of classes: `$config->when([ApiController::class, WebController::class])`.

### Scalar parameters

`needs()` also takes the name of a constructor parameter, with its `$`:

```php
$config->when(PaymentGateway::class)
    ->needs('$apiTimeout')
    ->give(30);
```

The value is passed as it is, so a class name arrives as a string. A closure is called when the value is needed. To give an object to a named parameter, return it from a closure: `->needs('$logger')->give(static fn ($container) => $container->get(FileLogger::class))`.

## Constructor Injection with `#[Inject]`

The container fills constructor parameters by their type. Most classes need nothing else. Use `#[Inject]` to choose a class for one parameter, or to fill a property.

```php
use Gacela\Framework\Attribute\Inject;

final class CatalogService
{
    public function __construct(
        #[Inject] private readonly LoggerInterface $logger,
        #[Inject(RedisCache::class)] private readonly CacheInterface $cache,
    ) {}
}
```

- `#[Inject(RedisCache::class)]` gives this parameter a `RedisCache`, whatever `addBinding()` says for `CacheInterface`.
- `#[Inject]` without an argument changes nothing for a constructor parameter. It marks it in `debug:dependencies`.

Import `Gacela\Framework\Attribute\Inject`. The container's own `Inject` attribute works too.

### On properties

For a class whose constructor you cannot change, such as one that extends a vendor class:

```php
final class CatalogController extends VendorController
{
    #[Inject]
    private LoggerInterface $logger;

    #[Inject(RedisCache::class)]
    private CacheInterface $cache;
}
```

Private, protected and inherited properties work. Prefer the constructor everywhere else: it shows the dependency, and works with a plain `new`.

A `readonly` property and one without a type or with a scalar type are refused with a message. A `static` property is ignored.

### Resolution order

For `#[Inject($override)] Type $p` on a class `Consumer`, the container tries:

1. A runtime override passed to `make()` under `$p`'s name → use it (top-level parameters only).
2. `$config->when(Consumer)->needs('$p')->give(X)` (a **named** contextual binding, matched on the parameter name) → use `X` as it is, or what it returns when it is a closure.
3. `#[Inject($override)]` set → resolve `$override`.
4. **`$p` has a default value → use the default.**
5. `$config->when(Consumer)->needs(Type)->give(X)` → resolve `X`.
6. Something is registered under `Type` → use it: `addFactory()`, `addLazy()`, `addAlias()` or a Provider's `set()` before `addBinding()`.
7. `Type` is an instantiable class → `new Type(...)` with recursive autowire.
8. Otherwise → throw `DependencyNotFoundException`.

> **A default beats a binding by type.** `__construct(?Engine $engine = null)` gets `null` even with
> `addBinding(Engine::class, RealEngine::class)`, or any other registration for `Engine`. Remove the default, or name the class with
> `#[Inject(RealEngine::class)]`.

A `?Foo` without a default and without a binding is not `null`: it throws `DependencyNotFoundException`.

### Interactions

- **The id must be the type of the parameter.** `addFactory(Clock::class, …)` fills a `Clock $clock`, and `addFactory('clock', …)` does not. Read that one with `get('clock')`.
- Do not use `addProtected()` with a type as its id: the parameter gets the closure, which is a `TypeError`.
- The same order applies to the constructor of a Facade, Factory, Config or Provider.
- `#[Inject]` does not replace `#[ServiceMap]` or `ServiceResolverAwareTrait`.

### Visibility in tooling

`vendor/bin/gacela debug:dependencies <Class>` lists every constructor parameter and how it is filled:

```
✓ $logger LoggerInterface (inject)
✓ $cache CacheInterface (inject -> App\Cache\RedisCache)
```

Add `--tree` for the dependencies of the dependencies, with bindings applied:

```
vendor/bin/gacela debug:dependencies "App\Catalog\CatalogService" --tree
```

```
Dependency tree for App\Catalog\CatalogService
============================================================

  ├── ✓ $repository: App\Catalog\ProductRepository (autowired)
  │   └── ✗ $indexer: App\Search\IndexerInterface (unresolvable)
  ├── ✓ $cache: App\Cache\RedisCache (binding)
  └── ✓ $logger: Psr\Log\LoggerInterface (instance)

Dependencies: 4
```

Here the missing `IndexerInterface` belongs to the repository. A constructor cycle is marked `(cycle)`. `Dependencies` counts each class once.

Each node reports how the container will supply it:

| Marker | Meaning |
|---|---|
| `binding` | an explicit binding is registered for the id |
| `instance` | the container already holds an instance, or a singleton it resolved |
| `autowired` | nothing registered, but the class will be constructed on demand |
| `unresolvable` | the container owns nothing and the class cannot be built |

### Migration from `ServiceResolverAwareTrait`

Before:

```php
final class PhelRunCommand extends Command
{
    use ServiceResolverAwareTrait;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @psalm-suppress InternalMethod */
        $this->getFacade()->clearCache();
        return self::SUCCESS;
    }
}
```

After:

```php
use Gacela\Framework\Attribute\Inject;

final class PhelRunCommand extends Command
{
    public function __construct(
        #[Inject] private readonly PhelFacadeInterface $phel,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->phel->clearCache();
        return self::SUCCESS;
    }
}
```

### Symfony `Command` classes

When Symfony's own container builds the command, `#[Inject]` has no effect on its own. The [Symfony bundle](../bridges/symfony-bridge/README.md) that ships with Gacela makes it work.

## Class Attributes: `#[Singleton]`, `#[Factory]` and `#[Lazy]`

Say how long a service lives on the class itself. This works for any class the container builds, `getProvidedDependency()` included:

```php
use Gacela\Container\Attribute\Factory;
use Gacela\Container\Attribute\Singleton;

#[Singleton]
final class ConnectionPool {}   // one instance, cached and reused

#[Factory]
final class ReportBuilder {}    // fresh instance on every resolution
```

The three live in `Gacela\Container\Attribute`, unlike `#[Inject]`. Check the import when one seems to have no effect: PHP ignores an attribute whose class does not exist.

The same with a registration:

| Attribute | Imperative equivalent |
|---|---|
| `#[Singleton]` on `Pool` | `$container->set(Pool::class, new Pool())` in a provider |
| `#[Factory]` on `Builder` | `$config->addFactory(Builder::class, static fn() => new Builder())` |
| `#[Inject(X::class)]` on a param | `$config->when(Consumer::class)->needs(Type::class)->give(X::class)` |
| `#[Lazy]` on `Report` | `$config->addLazy(Report::class, static fn() => new Report())`, or `$container->lazy(Report::class)` in a provider for a class you cannot annotate |

- `#[Singleton]` keeps one instance per container. Each module has its own container, so two modules get two instances, unless the application container built the class first. Then they share that one.
- Without an attribute, a class is built again on each read. `#[Factory]` says the same explicitly.
- `#[Factory]` does not change `Gacela::get()`, which keeps one instance per id until `Gacela::resetRequestState()`.
- `#[Lazy]` gives an instance whose constructor runs when something first uses it. It needs PHP 8.4; on 8.3 the constructor runs at once.

### Resolving domain objects by type with `make()`

`make()` in a Factory builds a class and fills its constructor from the module's container:

```php
final class CheckoutFactory extends AbstractFactory
{
    public function createCheckoutService(): CheckoutService
    {
        // Constructor autowired; #[Inject]/#[Singleton]/#[Factory] honored.
        return $this->make(CheckoutService::class);
    }
}
```

The return type is the class you name. Pass arguments by parameter name to override them; the instance is then always new:

```php
$this->make(CheckoutService::class, ['currency' => 'EUR']);
```

For a value that is always the same, use `when()->needs('$currency')->give(...)`.

## Definitions as Data

`loadDefinitions()` takes the same registrations as data, for wiring that is generated or shared between environments. Pass an array, or the path of a `.php` file that returns one or of a `.json` file:

```php
return static function (GacelaConfig $config): void {
    $config->loadDefinitions([
        LoggerInterface::class => FileLogger::class,              // interface => concrete
        Database::class => ['singleton' => DatabasePool::class],  // explicit lifetime
        'db.dsn' => ['value' => 'pgsql://localhost/app'],         // a config value
        'logger' => ['alias' => LoggerInterface::class],
        Metrics::class => ['singleton' => Metrics::class, 'tags' => ['reporters']],
    ]);

    $config->loadDefinitions(__DIR__ . '/config/services.json');
};
```

- **Order.** Definitions apply after the method calls, in the order declared, and the last one wins. So a definitions file overrides `addBinding()`. `tags` add up.
- **Paths are used as given**, so write them with `__DIR__`. A missing or invalid file throws.
- **YAML:** pass the parsed array, `$config->loadDefinitions(Yaml::parseFile(__DIR__ . '/services.yaml'))`.
- **Events.** Each id emits a `BindingRegisteredEvent`, like any other registration.
- **Scope.** They reach every module and the constructors of the four pillars. For one module only, call `Container::load()` in its Provider:

```php
final class Provider extends AbstractProvider
{
    #[Override]
    public function provideModuleDependencies(Container $container): void
    {
        $container->load([Clock::class => SystemClock::class]);
    }
}
```

## Quick Reference

| Type | Behavior | Use Case |
|------|----------|----------|
| Regular (binding) | New instance each resolution | Stateless services, repositories |
| Conditional (`addBindingIf`) | Binds only if unbound | Plugin defaults that apps can override |
| Factory | New instance each call | Stateful services, request-scoped |
| Protected | Returns closure as-is | A service that is itself a closure |
| Alias | Points to another service | Backward compatibility, short names |
| Contextual | Different impl per class | Per-controller loggers, context-specific deps |
| `#[Inject]` | Constructor-param opt-in | Explicit concrete override, tool visibility |
| `#[Singleton]` | One cached instance per container | Shared stateful services, no registration needed |
| `#[Factory]` | New instance each resolution | Explicit fresh-instance intent on the class |
| `loadDefinitions()` | Bindings described as data | Generated, shared or per-environment wiring |

## Example

```php
return static function (GacelaConfig $config): void {
    // Binding (new instance each time, unless MySqlDatabase has #[Singleton])
    $config->addBinding(Database::class, MySqlDatabase::class);

    // Factory (new instance each time)
    $config->addFactory('query.builder', static fn($c) =>
        new QueryBuilder($c->get(Database::class))
    );

    // Protected (store callable)
    $config->addProtected('db.factory', static fn() => new Database());

    // Alias
    $config->addAlias('db', Database::class);
};
```

## Underlying container features gacela does not expose

**Compiled constructor plans** (`writeCompiledCache()`, `writeCompiledFactories()`, `useCompiledFactories()`). Gacela does not use them: loading the file for 300 classes takes 1.008 ms, and it saves 0.233 ms. The methods are there on Gacela's container if you measure a gain in your application.
