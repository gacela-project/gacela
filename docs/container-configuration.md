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

Every call to `$container->get('session')` returns a new instance.

`Gacela::get()` and `Gacela::getRequired()` cache one instance per id, including factory services, until `Gacela::resetRequestState()` clears the Locator. Read a factory through `Gacela::container()->get()` or through `getProvidedDependency()` in a module Factory to get a new instance each time.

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

**The id may name an interface**, which is the point: one registration covers every implementation, because the match is made against the resolved instance rather than by looking the requested id up in a map.

Hooks fire on container-level resolution — `get()`, `getOrFail()` and `make()` — in registration order. A class the container autowires as a *nested* constructor dependency is not resolved at this level, so hooks do not fire for it. A callback that throws drops the built instance rather than leaving a half-wired one for the next caller, and keeps the registration: a shared service (a handler registry, a plugin stack, a Provider's `set()`) is built again on the next `get()`, and a factory (`addFactory()`, `addLazy()`) builds afresh as always. A container with no hooks pays nothing per resolution.

Hooks configured here are app-wide and are inherited by the scoped containers that module Factories use.

**A hook fires once per resolution, not once per instance.** A shared instance fetched three times runs the callback three times, on the same object — the constructor ran once, the hook ran three times. Write callbacks so that repeating them is harmless: the `setLogger()` example above is idempotent, whereas appending to a collection, incrementing a counter or registering a listener is not, and would need its own guard.

Reach for `extendService()` instead when you need to *replace* what comes out, and for a [`ServiceResolvedEvent`](events.md) listener when you only want to observe.

## Service Aliases

Reference the same service with different names. An alias configured with `addAlias()` may point to another configured alias; a loop is refused at bootstrap and its ids are listed.

```php
return static function (GacelaConfig $config): void {
    $config->addBinding(LoggerInterface::class, FileLogger::class);
    $config->addAlias('logger', LoggerInterface::class);
};

// Both resolve to the same service -- same class, same wiring:
$container->get(LoggerInterface::class);
$container->get('logger');
```

Not to the same *object*: a binding is wiring, and the container builds it per resolution. See [what is cached and what is not](#what-is-cached-and-what-is-not) for the shapes that do share an instance.

## What is cached and what is not

A binding says *how* to build something, not *what* was built, so the container builds it again on each resolution — through `get()` and through `getProvidedDependency()` in a module Factory alike:

```php
$config->addBinding(LoggerInterface::class, FileLogger::class);

$container->get(LoggerInterface::class) === $container->get(LoggerInterface::class);   // false
```

Three things do hand back one instance:

| | |
|---|---|
| `#[Singleton]` on the class | cached per container, and each module Factory keeps one |
| `$container->set($id, ...)` in a Provider | the resolved value is kept under that id |
| `addBinding($id, $object)` with an already-built object | there is nothing left to build |

This is the opt-in caching described under [class attributes](#class-attributes-singleton-factory-and-lazy): reach for `#[Singleton]` when a service must be shared, rather than assuming a binding shares it. It matters most for a service that builds something internally on first use — a connection, a warmed lookup table — which is rebuilt with the object every time.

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

Within one container the rule is the same for every source: a registered service beats a binding. `addLazy()` and `addFactory()` register the value itself, while `addBinding()` only says which class to build for a type, and the container looks for a registered value before it builds anything. Two registrations of the same kind replace each other, and `gacela.php` comes last.

A module owns its own wiring: the Provider registers on the module container after the application's services, and only `extendService()` and `extendProviderService()` reach into it from the application. The first one stops when the application container also provides the id, which is what the last two `extendService()` rows say. `doctor` reports both under **service extensions**; drop one of the two registrations, or use `addLazy()` in place of `addBinding()`.

## Conditional Bindings

Register a binding only when the key is not already bound — a default that the application (or an earlier binding) can override. Useful for plugins that want to ship a sensible default without clobbering a host application's choice.

```php
return static function (GacelaConfig $config): void {
    // App opts into its own logger.
    $config->addBinding(LoggerInterface::class, JsonLogger::class);

    // A plugin provides a fallback; skipped because the key is already bound.
    $config->addBindingIf(LoggerInterface::class, NullLogger::class);
};

// Resolves to JsonLogger.
$container->get(LoggerInterface::class);
```

`addBindingIf()` compares against the bindings already declared in the same config. If no binding exists for the key, it behaves exactly like `addBinding()`.

A package does not write into the application's `gacela.php`, though, so the arrangement it actually ships is an extending config:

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

This works because extending configs run against the *same* `GacelaConfig`, so the package's `addBindingIf()` can see what the application bound. The order of the two lines does not matter: extending configs run after the whole closure has.

**Between separate config sources there is nothing to see yet**, and the usual merge order decides instead. `gacela.php` merges onto the bootstrap closure, so a conditional binding in `gacela.php` still replaces an unconditional one in the closure — the same as a plain `addBinding()` would:

```php
Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
    $config->addBinding(ClockInterface::class, FrozenClock::class);
});

// gacela.php
$config->addBindingIf(ClockInterface::class, SystemClock::class);

// Resolves to SystemClock: the condition had no sibling binding to compare against.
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

When `UserController` requests `LoggerInterface`, it receives `FileLogger`. When `AdminController` requests the same interface, it receives `DatabaseLogger`.

You can also bind to multiple classes at once:

```php
$config->when([ApiController::class, WebController::class])
    ->needs(CacheInterface::class)
    ->give(RedisCache::class);
```

### Scalar parameters

`needs()` also accepts a constructor parameter name (prefixed with `$`), so a class-specific scalar can be injected without a config lookup:

```php
$config->when(PaymentGateway::class)
    ->needs('$apiTimeout')
    ->give(30);
```

Any non-class value works: strings, numbers, booleans, arrays — or a closure when the value should be built lazily. A name is matched as it is, so a class-string arrives as a string. To give an object to a named parameter, return it from a closure: `->needs('$logger')->give(static fn ($container) => $container->get(FileLogger::class))`.

## Constructor Injection with `#[Inject]`

The container autowires constructor parameters by type-hint. For most cases that's all you need — declare the type, the container resolves it.

`Gacela\Framework\Attribute\Inject` is the import to reach for — the same namespace as every other Gacela attribute. It subclasses the container's own, and the container reads attributes with `ReflectionAttribute::IS_INSTANCEOF`, so either import works and both may appear in one codebase.

`#[Inject]` is the opt-in for the two cases autowiring alone can't express: disambiguating an interface with multiple possible concretes, and marking a parameter as explicitly container-owned for tooling like `debug:dependencies`.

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

- `#[Inject]` with no argument flags the parameter for the container — the type hint drives resolution.
- `#[Inject(RedisCache::class)]` routes this specific parameter to `RedisCache`, independent of any global `addBinding` for `CacheInterface`.

### On properties

`#[Inject]` also targets properties, for classes whose constructor is not yours to change — a base class from a vendor package, or one whose signature is fixed by a framework contract.

```php
final class CatalogController extends VendorController
{
    #[Inject]
    private LoggerInterface $logger;

    #[Inject(RedisCache::class)]
    private CacheInterface $cache;
}
```

Private, protected and inherited properties all work. Constructor injection stays the default for everything else: a dependency in the signature is visible to a reader, and to a plain `new` outside the container.

Three cases are rejected by name rather than by a raw PHP error, because none of them can work:

- `readonly` — only writable from inside the declaring class. Promote it to a constructor parameter, which keeps it readonly.
- untyped or scalar-typed — there is nothing for the container to resolve.
- `static` — ignored entirely; state shared by every instance is not a dependency of any one of them.

A property promoted in the constructor is injected by the constructor, not twice.

A cycle reached through an injected property still raises `CircularDependencyException`: property injection runs inside the same resolution stack, so it is not a way around the diagnostic.

### Resolution order

For `#[Inject($override)] Type $p` on a class `Consumer`, the container tries:

1. A runtime override passed to `make()` under `$p`'s name → use it (top-level parameters only).
2. `$config->when(Consumer)->needs('$p')->give(X)` (a **named** contextual binding, matched on the parameter name) → use `X` as it is, or what it returns when it is a closure.
3. `#[Inject($override)]` set → resolve `$override`.
4. **`$p` has a default value → use the default.**
5. `$config->when(Consumer)->needs(Type)->give(X)` → resolve `X`.
6. `$config->addBinding(Type, X)` → resolve `X`.
7. `Type` is an instantiable class → `new Type(...)` with recursive autowire.
8. Otherwise → throw `DependencyNotFoundException`.

> **A default beats the type-based bindings below it.** Step 4 returns before
> the container looks at contextual bindings by type or at `addBinding()`. So
> `__construct(?Engine $engine = null)` resolves to `null` even with
> `addBinding(Engine::class, RealEngine::class)` registered — the binding is
> silently not applied. Leave the default off a parameter you expect the
> container to fill, or name the class with `#[Inject(RealEngine::class)]`,
> which is checked first. A bare `#[Inject]` names no class, so the default
> still wins.

Nullability changes nothing on its own: a `?Foo` with no default and no binding is **not** resolved to `null`, it throws `DependencyNotFoundException` like any other unresolvable parameter. Only a default produces `null`.

### Interactions

- Contextual bindings win over global `addBinding` — by name at step 2, by type at step 5, both before `addBinding` at step 6.
- **Only the by-type registrations can fill a parameter.** The list above never consults the id-keyed registries, so `addFactory()`, `addProtected()`, `addAlias()` and `addLazy()` do not satisfy a constructor argument — read those back with `get($id)`. `addBinding()`, `when()` and `loadDefinitions()` are the ones autowiring sees.
- Protected services (`addProtected`) cannot be injected — they're stored as raw closures and the container won't instantiate them.
- The same list applies wherever the container builds something, **including the constructor of a Facade, Factory, Config or Provider**. Those four are built by the class resolver, from its own container — configured from this same `gacela.php`, so a declaration reaches them exactly as it reaches a module's services.
- `#[Inject]` does not replace `#[ServiceMap]` or `ServiceResolverAwareTrait` — those serve a different `__call`-based dispatch use case and remain supported.

### Visibility in tooling

`vendor/bin/gacela debug:dependencies <Class>` lists every constructor parameter with its resolution kind. `#[Inject]` parameters show up tagged `inject`, with the override concrete rendered inline when present:

```
✓ $logger LoggerInterface (inject)
✓ $cache CacheInterface (inject -> App\Cache\RedisCache)
```

That view stops at the constructor, and it is derived from type hints. Add `--tree` to append the **transitive** dependencies, taken from the container's own resolution view rather than re-derived — so bindings and contextual bindings are already applied, and a bound interface is listed as the concrete that will actually be built:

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

Nodes are drawn where they sit and labelled with the constructor parameter that pulled them in, so a missing dependency several levels down says *whose* it is — `IndexerInterface` above is the repository's problem, not the service's. A constructor cycle is marked `(cycle)` and cut rather than followed, because a broken graph is exactly what this command gets opened for.

`Dependencies` counts distinct classes, so one pulled in by three parents counts once and is drawn three times.

Each node reports how the container will supply it:

| Marker | Meaning |
|---|---|
| `binding` | an explicit binding is registered for the id |
| `instance` | the container already holds an instance, or a singleton it resolved |
| `autowired` | nothing registered, but the class will be constructed on demand |
| `unresolvable` | the container owns nothing and the class cannot be built |

The distinction comes from `Container::provides()`, which asks whether the container *owns* something for an id. That is narrower than `has()`, which is also true of anything merely autowirable — and it is the difference the one-level view could not express, because an interface with a binding read the same as one without.

An unresolvable node is printed, not thrown: the command stays a diagnostic.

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

Trait gone. `@psalm-suppress` gone. Dependency visible to tooling.

### Symfony `Command` classes

Symfony `Command` constructors are autowired by Symfony's own container. `#[Inject]` on a Symfony-managed class does not take effect on its own — a compiler pass is required to route `#[Inject]` parameters to Gacela before Symfony's autowire claims them. The [Symfony bundle](../bridges/symfony-bridge/README.md) that ships with Gacela registers this pass; adopt it in projects where Symfony owns the container.

## Class Attributes: `#[Singleton]`, `#[Factory]` and `#[Lazy]`

Instead of registering a binding or an `addFactory()` closure, module authors can annotate the service class itself. Any class resolved through the container — including via `getProvidedDependency()` in a Gacela `Factory` — honors these:

```php
use Gacela\Container\Attribute\Factory;
use Gacela\Container\Attribute\Singleton;

#[Singleton]
final class ConnectionPool {}   // one instance, cached and reused

#[Factory]
final class ReportBuilder {}    // fresh instance on every resolution
```

The three live in `Gacela\Container\Attribute`, unlike `#[Inject]`. Check the import when one seems to have no effect: PHP ignores an attribute whose class does not exist.

`#[Factory]` produces a fresh instance through the container or `getProvidedDependency()` in a module Factory. `Gacela::get()` and `Gacela::getRequired()` still cache one instance per id until `Gacela::resetRequestState()` clears the Locator.

```php
final class MyModuleFactory extends AbstractFactory
{
    public function createPool(): ConnectionPool
    {
        /** @var ConnectionPool */
        return $this->getProvidedDependency(ConnectionPool::class);  // same instance every call
    }
}
```

The attribute lives with the class, so the lifetime choice travels with the code instead of a `gacela.php` entry. Equivalent imperative registrations:

| Attribute | Imperative equivalent |
|---|---|
| `#[Singleton]` on `Pool` | `$container->set(Pool::class, new Pool())` in a provider |
| `#[Factory]` on `Builder` | `$config->addFactory(Builder::class, static fn() => new Builder())` |
| `#[Inject(X::class)]` on a param | `$config->when(Consumer::class)->needs(Type::class)->give(X::class)` |
| `#[Lazy]` on `Report` | `$config->addLazy(Report::class, static fn() => new Report())`, or `$container->lazy(Report::class)` in a provider for a class you cannot annotate |

Notes:

- `#[Singleton]` instances are cached per container. Each Gacela module factory keeps one container, so repeated resolves through the same module share the instance.
- Without any attribute, an unregistered class is autowired fresh on each `get()` — `#[Singleton]` is the opt-in for caching, `#[Factory]` documents the fresh-instance intent explicitly.
- Constructor params of attribute-annotated classes still go through the normal resolution order (bindings, contextual bindings, `#[Inject]`).
- `#[Lazy]` returns a real instance of the class whose constructor has not run yet; touching any property or method initializes it. Useful for an expensive service a given request may never reach. **Requires PHP 8.4** for native lazy objects — on 8.3 the class is constructed eagerly instead, which is unobservable apart from the timing, so it is safe to annotate either way.

### Resolving domain objects by type with `make()`

`AbstractFactory::make()` gives a `create*()` method a typed, autowiring construction path through the same module container — so a factory can resolve a domain object by type instead of hand-`new`ing it and wiring each argument:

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

- The return type is inferred from the class-string, so no `/** @var */` is needed at the call site (unlike `getProvidedDependency()`, which returns `mixed`).
- Pass runtime overrides by parameter name to override specific constructor arguments; the instance is then always built fresh:

  ```php
  $this->make(CheckoutService::class, ['currency' => 'EUR']);
  ```

  Scalars/config are best expressed as contextual bindings (`when()->needs('$currency')->give(...)`) rather than string locator keys.
- Additive and opt-in: existing `getProvidedDependency()` and hand-wired `create*()` methods keep working unchanged.

## Definitions as Data

Every binding above is a method call in a closure. When the wiring is generated, shared between environments, or reviewed as a diff, you want it as *data* instead — `loadDefinitions()` takes a definitions array, or the path of a `.php` file returning one or a `.json` file holding one:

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

Each entry ends up calling the registration method it stands for, so a definition behaves exactly like the imperative call it replaces.

**Ordering.** Sources apply in the order declared, and *after* the imperative registrations — so a later source overrides an earlier one, and a definitions file overrides `addBinding()`. That is the point: an environment override file that lost to the code it is meant to override could not do its job. `tags` accumulate instead of overriding, the way `tag()` does.

**Scope.** App-wide, reaching every module container *and* the container that builds the four pillars, like `addBinding()` — so an interface a Facade, Factory, Config or Provider takes in its constructor can be declared as data. For definitions local to one module, call `Container::load()` in that module's Provider:

```php
final class Provider extends AbstractProvider
{
    public function provideModuleDependencies(Container $container): void
    {
        $container->load([Clock::class => SystemClock::class]);
    }
}
```

**Paths are used as given.** Unlike `enableFileCache()`, a definitions path is not rebased under the application root — write it with `__DIR__`. A missing, unreadable or unparsable file throws rather than leaving the wiring half-applied.

**Definitions announce themselves.** Each id a source registers emits a `BindingRegisteredEvent`, the same as an imperative binding, so a listener counting registrations sees the whole container.

**No YAML.** Neither the container nor gacela takes a parser dependency for it. Pass the parsed array instead:

```php
$config->loadDefinitions(Yaml::parseFile(__DIR__ . '/services.yaml'));
```

## Quick Reference

| Type | Behavior | Use Case |
|------|----------|----------|
| Regular (binding) | New instance each resolution | Stateless services, repositories |
| Conditional (`addBindingIf`) | Binds only if unbound | Plugin defaults that apps can override |
| Factory | New instance each call | Stateful services, request-scoped |
| Protected | Returns closure as-is | Lazy initialization, callable configs |
| Alias | Points to another service | Backward compatibility, short names |
| Contextual | Different impl per class | Per-controller loggers, context-specific deps |
| `#[Inject]` | Constructor-param opt-in | Explicit concrete override, tool visibility |
| `#[Singleton]` | One cached instance per container | Shared stateful services, no registration needed |
| `#[Factory]` | New instance each resolution | Explicit fresh-instance intent on the class |
| `loadDefinitions()` | Bindings described as data | Generated, shared or per-environment wiring |

## Example

```php
return static function (GacelaConfig $config): void {
    // Singleton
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

Almost everything `gacela-project/container` offers now has a gacela entry point. Four things that used to be listed here no longer belong to it: **service tagging** is `GacelaConfig::tag()` (see [getting a dependency](getting-a-dependency.md#collect-several-implementations)), **resolution hooks** are `GacelaConfig::afterResolving()` (above), **`make()` with runtime parameters** is documented above as the supported way to override a constructor argument, and **`createScope()`** is what `AbstractFactory` builds every module container from.

One thing is left out, and why:

- **Compiled constructor plans on disk** (`writeCompiledCache()` and the generated factories that go with it): re-measured on container 2.0.1 and still not worth it, now with a sharper reason than "the saving is small". The saving is real but *smaller than the file*: materialising a 300-class plans file costs 1.008ms per process, while resolving all 300 of those classes saves 0.233ms — a net loss of 0.775ms. Compiling a class costs about six times the reflection it avoids, so no subset of classes makes it pay, and a build stamp does not rescue it — the cost is hydrating the array, not the per-class `stat` it replaces. What removes the repeated reflection is the shared plan cache, which is on by default and costs nothing. Nothing is hidden, though: the decorator forwards `writeCompiledCache()`, `writeCompiledFactories()`, `useCompiledFactories()` and `compileReport()` — the two writers taking an optional build stamp — so an application that has measured its own case can wire the files up itself.
