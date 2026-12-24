# Events

Gacela dispatches events while it bootstraps, reads config, resolves classes, wires providers and touches caches. Listen to them for debugging, profiling, tracing and CI guards. Your modules can dispatch [their own](#your-own-events).

## Dispatch model

- An event is a small immutable class that implements `GacelaEventInterface` (one method, `toString()`).
- Without a listener for an event, the event object is not created. Unused events cost nothing.
- A listener is a callable that receives the event. It cannot stop or change it.
- A specific listener matches **by inheritance**: it runs for the class it names and for everything that extends or implements it. `AbstractGacelaClassResolverEvent::class` covers all four resolver events.
- An exception in a listener is not caught, so it stops the operation that dispatched the event. Use `try` in a listener that can fail.
- `GacelaConfig::disableEventListeners()` turns off every registered listener. `vendor/bin/gacela doctor` reports listeners registered while it is in effect.

Two kinds of listeners:

```php
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Event\GacelaEventInterface;
use Gacela\Framework\Event\ClassResolver\ResolvedClassCreatedEvent;
use Gacela\Framework\Gacela;

Gacela::bootstrap($appRootDir, static function (GacelaConfig $config): void {
    // Generic: receives every event
    $config->registerGenericListener(static function (GacelaEventInterface $event): void {
        error_log($event->toString());
    });

    // Specific: receives that event class and everything below it
    $config->registerSpecificListener(
        ResolvedClassCreatedEvent::class,
        static function (ResolvedClassCreatedEvent $event): void {
            error_log('created: ' . $event->classInfo()->getCacheKey());
        },
    );
});
```

A generic listener makes every dispatch create its event, hot paths included. In production, prefer a specific listener on the narrowest type that covers what you need. `registerSpecificListener(GacelaEventInterface::class, …)` also hears everything, at the same cost.

## Two sources, one set of listeners

You can register listeners in the `Gacela::bootstrap()` closure, in `gacela.php` and in `gacela-{APP_ENV}.php`. All of them run:

- In the order of declaration, the closure's first. For one event, generic listeners run before specific ones.
- Once per registration. The same callable registered in two places runs twice.

## Lifecycle ordering

```
Gacela::bootstrap()
 ├─ PackageConfigMergedEvent         (per discovered package, in merge order)
 ├─ GacelaBootstrapStartedEvent      (after setup assembly, including gacela.php)
 ├─ ReadPhpConfigEvent               (per config file)
 ├─ ConfigInitializedEvent
 └─ GacelaBootstrapFinishedEvent

first Facade/Factory/Config access (per module)
 ├─ ClassName*Event                  (find the class name; cached vs candidates)
 ├─ ResolvedClass*Event              (created / cached / parent / default)
 ├─ BindingRegisteredEvent           (per configured binding, on container build)
 ├─ ProviderRegisteredEvent          (module provider wired)
 └─ ServiceResolvedEvent             (per service, first `get()` on the container)
```

## Your own events

With events, one module reacts to another without either depending on the other: Billing announces `InvoiceIssued`, Notification sends the mail, and Billing does not know about it.

**1. The event is a class implementing `GacelaEventInterface`.** Make it immutable, and let it carry facts, not objects of the module that raised it.

```php
namespace App\Billing\Event;

use Gacela\Framework\Event\GacelaEventInterface;

final class InvoiceIssued implements GacelaEventInterface
{
    public function __construct(
        private readonly string $invoiceNumber,
        private readonly string $customerName,
    ) {
    }

    public function invoiceNumber(): string
    {
        return $this->invoiceNumber;
    }

    public function customerName(): string
    {
        return $this->customerName;
    }

    public function toString(): string
    {
        return 'Invoice issued: ' . $this->invoiceNumber;
    }
}
```

**2. The Factory asks for the dispatcher by its interface:**

```php
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;

final class BillingFactory extends AbstractFactory
{
    public function createInvoiceIssuer(): InvoiceIssuer
    {
        return new InvoiceIssuer($this->getEventDispatcher());
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->getProvidedDependency(EventDispatcherInterface::class);
    }
}
```

It gives what `setEventDispatcher()` installed, or what you bind under `EventDispatcherInterface::class`, app-wide or in one module's Provider.

Dispatch behind a guard, so that nothing is created when nobody listens:

```php
if ($this->events->hasListeners(InvoiceIssued::class)) {
    $this->events->dispatch(new InvoiceIssued($number, $customerName));
}
```

**3. Register the listener** in the `Gacela::bootstrap()` closure or in `gacela.php`:

```php
use App\Billing\Event\InvoiceIssued;
use App\Notification\NotificationFacade;
use Gacela\Framework\Gacela;

$config->registerSpecificListener(
    InvoiceIssued::class,
    static function (InvoiceIssued $event): void {
        /** @var NotificationFacade $notifications */
        $notifications = Gacela::getRequired(NotificationFacade::class);
        $notifications->onInvoiceIssued($event);
    },
);
```

`gacela.php` is the one file that may know both modules. Get the Facade with `Gacela::getRequired()` instead of `new`, so a test double of it also receives the event.

**Or on the method that reacts.** `#[AsListener]` registers a public method without a line in `gacela.php`:

```php
use App\Billing\Event\InvoiceIssued;
use Gacela\Framework\Attribute\AsListener;

final class NotificationFacade extends AbstractFacade
{
    #[AsListener]
    public function onInvoiceIssued(InvoiceIssued $event): void
    {
        $this->getFactory()->createInvoiceMailer()->send($event);
    }
}
```

The type of the first parameter is the event, or name it: `#[AsListener(InvoiceIssued::class)]`. The class is resolved like `Gacela::getRequired()` on each event. It matches by inheritance and runs after the listeners from `gacela.php`.

What to know about `#[AsListener]`:

- It hears the events a module dispatches through `getProvidedDependency(EventDispatcherInterface::class)`. It does not hear Gacela's own events, events dispatched through `Config::getEventDispatcher()`, or a dispatcher you bound under `EventDispatcherInterface::class`.
- Put it on a concrete class. A subclass does not inherit it from an abstract one.
- An abstract class, a listener without an event, a misspelt event and a class the container cannot build are reported by `doctor`. The first two also fail the first module event.
- Classes are found under the same paths, and cached by the same rules, as [`#[Plugin]`](getting-a-dependency.md#typed--every-implementation-of-one-interface) classes.
- `disableEventListeners()` turns it off too. `debug:events` lists it, marked `#[AsListener]`.
- In a `bootstrapModule()` test only the module under test and the discovered packages are scanned. To test a listener in another module, bootstrap the application.

Two conventions:

- Put the event in the module's `Event` sub-namespace (`App\Billing\Event\InvoiceIssued`). Other modules may name classes there, while the rest of `App\Billing` stays private. See [module boundaries](module-boundaries.md).
- Events leave no import behind, so `debug:graph` does not show who listens. Use `debug:events`.

In tests, `GacelaTestCase::assertEventDispatched()` covers your events too: see [testing](testing.md). The [reference application](reference-app.md) has a complete example with `Billing` and `Notification`.

## Seeing what listens

```bash
vendor/bin/gacela debug:events
```

It prints the catalog below plus **your own events**, marked `project`, with the listeners registered for each. When a listener covers an event by inheritance, the listener column names the type it was registered for.

- `--listened` shows only events with a listener. An argument filters by class name: `debug:events App\`. `--json` adds a `source` per event and a `projectEvents` count.
- Your events are searched under `setAppModulePaths()`, or the application root, and inside `setProjectNamespaces()` when you set it. `vendor/` is not searched.
- An event of yours that is missing from the list usually lacks `implements GacelaEventInterface`. A listener for it is accepted and never runs; `doctor` reports it.
- It says when `disableEventListeners()` is in effect and when you supplied a dispatcher. It cannot see the listeners on your own bus.

## Event catalog

All classes live under `Gacela\Framework\Event\`. "Hot path" marks events that fire on every warm resolve, so a listener on them runs often.

### Bootstrap (`Event\Bootstrap`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `GacelaBootstrapStartedEvent` | `Gacela::bootstrap()` begins (after the setup is processed, including `gacela.php`) | `appRootDir()` | no |
| `PackageConfigMergedEvent` | an installed package's `extra.gacela.config` was read and merged — one per package, in merge order | `packageName()`, `configFile()`, `position()` | no |
| `GacelaBootstrapFinishedEvent` | bootstrap completed | `durationMs()` | no |

### Config (`Event\Config`, `Event\ConfigReader`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `ConfigInitializedEvent` | merged config built by `Config::init()` | `keyCount()` | no |
| `ConfigKeyReadEvent` | every `Config::get()` | `key()` | **yes** |
| `ConfigKeyNotFoundEvent` | `Config::get()` misses (default returned or exception thrown) | `key()` | no |
| `ConfigReader\ReadPhpConfigEvent` | a PHP config file is read | `absolutePath()` | no |

### Cacheable methods (`Event\Attribute`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `CacheableHitEvent` | a `#[Cacheable]` method is answered from storage | `className()`, `method()`, `cacheKey()` | **yes** |
| `CacheableMissEvent` | a `#[Cacheable]` method runs its callback | `className()`, `method()`, `cacheKey()`, `computeNanoseconds()`, `computeMilliseconds()`, `ttl()` | **yes** |

Together they give you the hit rate. If every call is a miss under PHP-FPM, the method is on the default storage, which ends with the process: see [cacheable methods](cacheable-methods.md#pluggable-storage-backend).

The duration covers the callback only, not the write to the storage.

### Class resolution (`Event\ClassResolver`)

All four resolver events extend `AbstractGacelaClassResolverEvent` and expose `classInfo()`.

| Event | Fires when | Hot path |
|---|---|---|
| `ResolvedClassCachedEvent` | resolve served from the in-memory instance cache | **yes** |
| `ResolvedClassCreatedEvent` | a new instance was created for the caller | no |
| `ResolvedClassTriedFromParentEvent` | resolution retried with the caller's parent class | no |
| `ResolvedCreatedDefaultClassEvent` | no class found; default (e.g. anonymous config) used | no |

### Class-name finding (`Event\ClassResolver\ClassNameFinder`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `ClassNameCachedFoundEvent` | class name served from cache | `cacheKey()`, `className()` | **yes** |
| `ClassNameValidCandidateFoundEvent` | a candidate class name exists | `className()` | no |
| `ClassNameInvalidCandidateFoundEvent` | a candidate class name does not exist | `className()` | no |
| `ClassNameNotFoundEvent` | no candidate matched | `classInfo()`, `resolvableTypes()` | no |

### Resolver caches (`Event\ClassResolver\Cache`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `ClassNameCacheCachedEvent` | class-name cache instance reused | — | **yes** |
| `ClassNamePhpCacheCreatedEvent` | file-backed class-name cache created | `cacheDir()` | no |
| `ClassNameInMemoryCacheCreatedEvent` | in-memory class-name cache created | — | no |
| `CustomServicesCacheCachedEvent` | custom-services cache instance reused | — | **yes** |
| `CustomServicesPhpCacheCreatedEvent` | file-backed custom-services cache created | — | no |
| `CustomServicesInMemoryCacheCreatedEvent` | in-memory custom-services cache created | — | no |

### Container (`Event\Container`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `ServiceResolvedEvent` | first `get()` of a service id on a container | `id()` | **yes** |
| `BindingRegisteredEvent` | a binding/factory/alias/contextual binding is registered on container build | `id()` | no |

### Provider (`Event\Provider`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `ProviderRegisteredEvent` | a module's provider wired its dependencies | `providerClass()`, `moduleName()` | no |

### Cache files (`Event\Cache`)

| Event | Fires when | Payload | Hot path |
|---|---|---|---|
| `CacheClearedEvent` | a Gacela cache file is deleted | `cacheFile()` | no |
| `CacheWriteFailedEvent` | a cache file could not be written | `cacheFile()` | no |
| `CacheWarmedEvent` | `vendor/bin/gacela cache:warm` finished | `moduleCount()`, `failedCount()`, `skippedCount()` | no |

Alert on `failedCount()`: a pillar that exists and could not be resolved. `skippedCount()` counts pillars a module does not have, which is normal.

## Cookbook

### Log every resolved class

```php
use Gacela\Framework\Event\ClassResolver\AbstractGacelaClassResolverEvent;

$config->registerSpecificListener(
    AbstractGacelaClassResolverEvent::class,
    static function (AbstractGacelaClassResolverEvent $event): void {
        error_log($event->toString());
    },
);
```

### Time the bootstrap

```php
use Gacela\Framework\Event\Bootstrap\GacelaBootstrapFinishedEvent;

$config->registerSpecificListener(
    GacelaBootstrapFinishedEvent::class,
    static function (GacelaBootstrapFinishedEvent $event): void {
        error_log(sprintf('gacela booted in %.2fms', $event->durationMs()));
    },
);
```

### Fail CI on unresolved classes

```php
use Gacela\Framework\Event\ClassResolver\ClassNameFinder\ClassNameNotFoundEvent;

$config->registerSpecificListener(
    ClassNameNotFoundEvent::class,
    static function (ClassNameNotFoundEvent $event): void {
        throw new RuntimeException('Unresolvable gacela class: ' . $event->toString());
    },
);
```

### Trace config key reads

```php
use Gacela\Framework\Event\Config\ConfigKeyReadEvent;

/** @var array<string,int> $reads */
$reads = [];
$config->registerSpecificListener(
    ConfigKeyReadEvent::class,
    static function (ConfigKeyReadEvent $event) use (&$reads): void {
        $reads[$event->key()] = ($reads[$event->key()] ?? 0) + 1;
    },
);
```

### Export a resolution timeline (profiler / OpenTelemetry)

```php
use Gacela\Framework\Event\GacelaEventInterface;

/** @var list<array{t: float, event: string}> $timeline */
$timeline = [];
$config->registerGenericListener(static function (GacelaEventInterface $event) use (&$timeline): void {
    $timeline[] = ['t' => microtime(true), 'event' => $event->toString()];
});

// Later: convert each entry into a span/annotation for your tracer, e.g.
// $span->addEvent($entry['event'], ['timestamp' => $entry['t']]);
```

## Custom dispatchers

`setEventDispatcher()` accepts any `EventDispatcherInterface`. Return `false` from its `hasListeners(string $eventClass): bool` for the events you do not need, and Gacela does not create them.

```php
Gacela::bootstrap($appRootDir, static function (GacelaConfig $config): void {
    $config->setEventDispatcher(new MyDispatcher($myBus));
});
```

### PSR-14, for a hosted application

It also accepts any `Psr\EventDispatcher\EventDispatcherInterface`, such as the bus of a Symfony or Laravel application:

```php
use Gacela\Framework\Bootstrap\GacelaConfig;
use Symfony\Component\EventDispatcher\EventDispatcher;

Gacela::bootstrap($appRootDir, static function (GacelaConfig $config) use ($dispatcher): void {
    // Symfony's, Laravel's, or any other PSR-14 implementation.
    $config->setEventDispatcher($dispatcher);
});
```

Gacela's events and your own then arrive on that bus.

**The cost:** PSR-14 cannot say what is subscribed, so every event is created and handed over, hot paths included. For less, implement Gacela's `EventDispatcherInterface` yourself and answer in `hasListeners()`.

To give a library that expects PSR-14 the dispatcher of this application, wrap it:

```php
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Event\Dispatcher\Psr14EventDispatcher;

final class ReportingFactory extends AbstractFactory
{
    public function createLibrary(): SomeLibrary
    {
        return new SomeLibrary(new Psr14EventDispatcher(
            $this->getProvidedDependency(EventDispatcherInterface::class),
        ));
    }
}
```

Outside a module, `Config::getInstance()->getSetupGacela()->getEventDispatcher()` is the same object. The wrapper returns the event, as PSR-14 requires, and does not dispatch one that arrives already stopped.

`disableEventListeners()` does not silence a dispatcher you supply. Return `false` from its `hasListeners()` instead.

### What it composes with

Registered listeners still run when you supply a dispatcher:

1. The configured listeners run first, in registration order.
2. Then your dispatcher receives the event, if its `hasListeners()` says yes.
