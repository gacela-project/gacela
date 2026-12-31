<?php

declare(strict_types=1);

namespace Gacela\Framework\Container;

use Closure;
use Gacela\Container\ClassSource;
use Gacela\Container\CompilationReport;
use Gacela\Container\Container as GacelaContainer;
use Gacela\Container\ContainerInterface as GacelaContainerInterface;
use Gacela\Container\ContainerStats;
use Gacela\Container\ContextualBindingBuilder;
use Gacela\Container\DependencyNode;
use Gacela\Container\Exception\ContainerException;
use Gacela\Container\Exception\DependencyNotFoundException;
use Gacela\Container\PlanCache;
use Gacela\Container\ValidationReport;
use Gacela\Framework\Bootstrap\ContainerConfigurationInterface;
use Gacela\Framework\Bootstrap\Package\PackageDiscoveryRegistry;
use Gacela\Framework\ClassResolver\Cache\GacelaFileCache;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Event\Container\BindingRegisteredEvent;
use Gacela\Framework\Event\Container\ServiceResolvedEvent;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;
use Gacela\Framework\Plugins\LazyHandlerRegistry;
use Gacela\Framework\Plugins\LazyPluginStack;
use Gacela\Framework\Plugins\Membership\AttributeMembership;
use Gacela\Framework\Plugins\Membership\ListenerMember;
use Gacela\Framework\Plugins\Membership\Members;
use Gacela\Framework\Plugins\Membership\MembershipCache;
use Gacela\Framework\Plugins\Membership\MembershipScanner;
use Gacela\Framework\Plugins\PluginStack;
use Throwable;
use WeakMap;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function class_exists;
use function count;
use function in_array;
use function is_object;
use function is_string;
use function str_starts_with;
use function strlen;
use function strval;
use function substr;

/**
 * Decorates the decoupled Container, adding the Locator and the service
 * lifecycle events.
 *
 * The inner container is `final`, so every method here forwards to it. A
 * method upstream adds outside `ContainerInterface` is unreachable until it is
 * forwarded here; {@see \GacelaTest\Integration\Architecture\ContainerForwardingCoverageTest}
 * checks that.
 *
 * @psalm-import-type BindingsMap from GacelaConfigFileInterface
 * @psalm-import-type Binding from \Gacela\Container\ContainerInterface
 * @psalm-import-type BindingsMap from \Gacela\Container\ContainerInterface as ContainerBindingsMap
 * @psalm-import-type StatsArray from \Gacela\Container\ContainerInterface
 * @psalm-import-type CompiledPlans from \Gacela\Container\PlanRegistry
 * @psalm-import-type AfterResolvingMap from ContainerConfigurationInterface
 * @psalm-import-type DefinitionSources from ContainerConfigurationInterface
 */
final class Container implements ContainerInterface
{
    use EventDispatchingCapabilities;

    private const string REPLACEMENT_PREFIX = 'gacela.replacement:';

    private const string PLUGIN_STACK_PREFIX = 'gacela.plugin-stack:';

    /**
     * Not `readonly`: {@see decorating()} wraps a scope the inner container
     * built, which arrives after this object does.
     */
    private GacelaContainer $inner;

    /** @var array<string, true> */
    private array $resolvedServiceIds = [];

    /** @var array<string, string> alias => id */
    private array $aliases = [];

    /**
     * Kept here because the inner container's `afterResolving()` fires for any
     * resolved value: a hook typed for an object would get a TypeError on a string.
     * Not static, so `Gacela::resetCache()` clears them with the container.
     *
     * @var AfterResolvingMap
     */
    private array $afterResolvingHooks = [];

    /**
     * The container built from the Gacela configuration, which holds the `#[Tag]`
     * members for itself and every scope taken from it. Null on any other
     * container. Held at the root so a scope gets them before what its own
     * Provider tagged.
     */
    private ?self $attributeTagsRoot = null;

    /**
     * The tags whose `#[Tag]` members the root already holds.
     *
     * @var array<string, true>
     */
    private array $attributeTagsJoined = [];

    /**
     * The ids this container was asked to extend.
     *
     * @var array<string, true>
     */
    private array $extendedIds = [];

    /**
     * Extensions that wait for this scope to register an id its parent has.
     *
     * @var array<string, list<Closure>>
     */
    private array $ownExtensions = [];

    /**
     * What this scope stores in place of what it is given.
     *
     * @var array<string, Closure>
     */
    private array $replacements = [];

    /** @var array<string, Closure> the same, for the scopes taken from this container */
    private array $replacementsInScopes = [];

    /** @var WeakMap<Closure, true>|null what {@see factory()} marked, when something is to be replaced */
    private ?WeakMap $factories = null;

    /**
     * @param BindingsMap $bindings
     * @param array<string, list<Closure>> $instancesToExtend
     * @param CompiledPlans $compiledPlans
     * @param PlanCache|null $planCache defaults to the process-wide cache every
     *   Gacela container shares; pass one to isolate a container instead
     */
    public function __construct(
        array $bindings = [],
        array $instancesToExtend = [],
        array $compiledPlans = [],
        ?PlanCache $planCache = null,
    ) {
        // Upstream types this map by class-string, yet its bind() takes any id.
        /** @psalm-suppress ArgumentTypeCoercion */
        $this->inner = (new GacelaContainer(
            $bindings, // @phpstan-ignore argument.type
            $instancesToExtend,
            $compiledPlans,
            $planCache ?? SharedPlanCache::getInstance(),
        ))->withSelfReference($this);
        $this->extendedIds = array_fill_keys(array_keys($instancesToExtend), true);
    }

    /**
     * The application container: every registration the configuration declares,
     * with a `BindingRegisteredEvent` for each.
     */
    public static function withConfig(Config $config): self
    {
        return self::withContainerConfiguration(
            $config->getSetupGacela(),
            $config->getFactory()->createGacelaFileConfig()->getBindings(),
        );
    }

    /**
     * The container the four pillars are constructed from, configured exactly like
     * {@see withConfig()}. It dispatches no `BindingRegisteredEvent`, or listeners
     * would count every registration twice.
     *
     * @internal
     */
    public static function forPillars(Config $config): self
    {
        return self::withContainerConfiguration(
            $config->getSetupGacela(),
            $config->getFactory()->createGacelaFileConfig()->getBindings(),
            announce: false,
        );
    }

    public function getLocator(): LocatorInterface
    {
        return Locator::getInstance($this);
    }

    public function get(string $id): mixed
    {
        try {
            /** @var mixed $service */
            $service = $this->inner->get($id);
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            throw UnboundDependencyAdvice::applyTo($dependencyNotFoundException);
        }

        // Guard first so a container with no listener pays nothing: no dedup-map
        // growth and no per-get work, keeping get() zero-cost when events are off.
        if (self::shouldDispatch(ServiceResolvedEvent::class) && !isset($this->resolvedServiceIds[$id])) {
            $this->resolvedServiceIds[$id] = true;
            self::dispatchEvent(new ServiceResolvedEvent($this->publicIdOf($id)));
        }

        if ($this->afterResolvingHooks !== []) {
            $this->fireAfterResolving($this->publicIdOf($id), $service);
        }

        return $service;
    }

    public function getOrFail(string $id): mixed
    {
        try {
            /** @var mixed $service */
            $service = $this->inner->getOrFail($id);
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            throw UnboundDependencyAdvice::applyTo($dependencyNotFoundException);
        }

        if ($this->afterResolvingHooks !== []) {
            $this->fireAfterResolving($id, $service);
        }

        return $service;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     * @param array<string, mixed> $parameters
     *
     * @return T
     */
    public function make(string $className, array $parameters = []): object
    {
        try {
            $instance = $this->inner->make($className, $parameters);
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            throw UnboundDependencyAdvice::applyTo($dependencyNotFoundException);
        }

        if ($this->afterResolvingHooks !== []) {
            $this->fireAfterResolving($className, $instance);
        }

        return $instance;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function resolve(callable $callable, array $parameters = []): mixed
    {
        try {
            return $this->inner->resolve($callable, $parameters);
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            throw UnboundDependencyAdvice::applyTo($dependencyNotFoundException);
        }
    }

    public function has(string $id): bool
    {
        return $this->inner->has($id);
    }

    /**
     * Whether the container owns something for this id: a binding, a stored
     * instance, or a singleton it has already resolved. {@see has()} is also true
     * of anything that can only be autowired.
     */
    public function provides(string $id): bool
    {
        return $this->inner->provides($id);
    }

    public function afterResolving(string $id, Closure $callback): void
    {
        $this->inner->afterResolving($id, $callback);
    }

    /**
     * @param Binding $concrete
     */
    public function bind(string $abstract, string|callable|object $concrete): void
    {
        $this->inner->bind($abstract, $concrete);
        $this->keepReplacement($abstract, $concrete);
    }

    /**
     * @param Binding|null $concrete
     */
    public function singleton(string $abstract, string|callable|object|null $concrete = null): void
    {
        $this->inner->singleton($abstract, $concrete);
        $this->keepReplacement($abstract, $concrete);
    }

    public function bound(string $id): bool
    {
        return $this->inner->bound($id);
    }

    /**
     * @param Binding $concrete
     */
    public function bindIf(string $abstract, string|callable|object $concrete): void
    {
        $this->inner->bindIf($abstract, $concrete);
        $this->keepReplacement($abstract, $concrete);
    }

    /**
     * @param Binding|null $concrete
     */
    public function singletonIf(string $abstract, string|callable|object|null $concrete = null): void
    {
        $this->inner->singletonIf($abstract, $concrete);
        $this->keepReplacement($abstract, $concrete);
    }

    /**
     * Store anything under an id: a Closure is resolved on first read, and
     * every other value is handed back as it was given.
     *
     * Keep `mixed`: Psalm offers to narrow it to `Closure`, which would reject
     * `$container->set(Pool::class, new Pool())`.
     */
    public function set(string $id, mixed $instance): void
    {
        // Another stack for the interface replaces the declared one for
        // getPluginStack() too, which reads the private id.
        if ($instance instanceof PluginStack && (isset($this->replacements[$id]) || $this->provides(self::pluginStackId($id)))) {
            try {
                $this->inner->set(self::pluginStackId($id), $instance);
            } catch (ContainerException) {
                // Read already. Said about the interface, the id the caller wrote.
                throw ContainerException::frozenInstanceOverride($id);
            }
        }

        if (isset($this->replacements[$id])) {
            $instance = $this->replacementOf($id, $instance);
        }

        // The inner container refuses to extend a string or a number, and calls
        // a value that happens to be callable, such as `'strtolower'`.
        $isPlainValue = isset($this->extendedIds[$id]) && $instance !== null && !is_object($instance);

        try {
            $this->inner->set($id, $isPlainValue ? static fn (): mixed => $instance : $instance);
        } catch (ContainerException $containerException) {
            if ($instance !== null || $containerException->getMessage() !== ContainerException::instanceNotExtendable()->getMessage()) {
                throw $containerException;
            }

            // Null leaves nothing to extend. The refusal dropped the extensions
            // that were waiting, so now it is stored.
            $this->inner->set($id, null);
        }

        if ($instance !== null) {
            $this->applyOwnExtensions($id);
        }
    }

    public function remove(string $id): void
    {
        $this->inner->remove($id);
    }

    /**
     * Drop what was built for `$id` and keep how to build it: a shared service
     * is built again on the next get(), a factory is left as it is.
     */
    public function forget(string $id): void
    {
        $this->inner->forget($id);
    }

    public function factory(Closure $instance): Closure
    {
        if ($this->replacements !== []) {
            /** @var WeakMap<Closure, true> $factories */
            $factories = $this->factories ?? new WeakMap();
            $factories[$instance] = true;
            $this->factories = $factories;
        }

        return $this->inner->factory($instance);
    }

    public function extend(string $id, Closure $instance): Closure
    {
        $this->extendedIds[$this->idBehind($id)] = true;

        return $this->inner->extend($id, $instance);
    }

    /**
     * Extend what this scope registers under an id that its parent has too.
     * {@see extend()} refuses that: it would change the service of the parent.
     *
     * @internal
     */
    public function extendOwn(string $id, Closure $extension): void
    {
        $id = $this->idBehind($id);
        $this->extendedIds[$id] = true;
        $this->ownExtensions[$id][] = $extension;
    }

    /**
     * Replace whatever a scope registers under the id from now on. A module's
     * Provider registers in its scope after the application, so an application
     * registration cannot replace its ids.
     *
     * @internal for the doubles of {@see \Gacela\Framework\Testing\GacelaTestCase}
     */
    public function replaceInScopes(string $id, Closure $service): void
    {
        $this->replacementsInScopes[$id] = $service;
    }

    public function protect(Closure $instance): Closure
    {
        return $this->inner->protect($instance);
    }

    /**
     * A child container that resolves everything this one resolves, plus what is
     * registered on it directly. {@see \Gacela\Framework\AbstractFactory} takes one
     * scope of the application container per Factory class, so `gacela.php` is
     * applied once and the reflection plans are shared.
     */
    public function createScope(): static
    {
        return $this->decorating($this->inner->createScope());
    }

    /**
     * Prove these classes resolve, without resolving them.
     *
     * @param list<class-string>|ClassSource $classNames
     */
    public function validate(array|ClassSource $classNames): ValidationReport
    {
        return $this->inner->validate($classNames);
    }

    /**
     * Hand $facade to service closures instead of this container. The constructor
     * already points the inner container at this decorator, which is how a closure
     * reaches {@see getLocator()}.
     */
    public function withSelfReference(GacelaContainerInterface $facade): self
    {
        $this->inner->withSelfReference($facade);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getRegisteredServices(): array
    {
        // PHP turns a numeric string key into an int, so '2024' comes back as one.
        $ids = array_filter(
            array_map(strval(...), $this->inner->getRegisteredServices()),
            static fn (string $id): bool => !str_starts_with($id, self::PLUGIN_STACK_PREFIX),
        );

        return array_values(array_unique(array_map(
            static fn (string $id): string => str_starts_with($id, self::REPLACEMENT_PREFIX) ? substr($id, strlen(self::REPLACEMENT_PREFIX)) : $id,
            $ids,
        )));
    }

    public function isFactory(string $id): bool
    {
        return $this->inner->isFactory($id);
    }

    public function isFrozen(string $id): bool
    {
        return $this->inner->isFrozen($id);
    }

    /**
     * @return ContainerBindingsMap
     */
    public function getBindings(): array
    {
        return $this->inner->getBindings();
    }

    /**
     * @param list<class-string> $classNames
     */
    public function warmUp(array $classNames): void
    {
        $this->inner->warmUp($classNames);
    }

    public function alias(string $alias, string $id): void
    {
        $this->inner->alias($alias, $id);
        $this->aliases[$alias] = $id;
        $this->keepReplacement($alias);
    }

    /**
     * Whether a service or a value is stored under this id, a null included:
     * {@see has()} is false for a stored null, and for an alias of one.
     *
     * @internal
     */
    public function isStored(string $id): bool
    {
        return in_array($this->idBehind($id), $this->getRegisteredServices(), true);
    }

    /**
     * What the id is bound to, when that is not a class. The container answers
     * null for it without an error.
     *
     * @internal
     */
    public function missingClassBehind(string $id): ?string
    {
        $concrete = $this->getBindings()[$this->idBehind($id)] ?? null;

        return is_string($concrete) && !class_exists($concrete) ? $concrete : null;
    }

    /**
     * A map gives the entries keys, readable with {@see self::taggedByKey()};
     * a list leaves them addressable only through {@see self::tagged()}.
     *
     * @param string|array<array-key, string> $ids
     */
    public function tag(string|array $ids, string $tag): void
    {
        $this->inner->tag($ids, $tag);
    }

    /**
     * Keyed entries come back under their key, unkeyed ones under their position.
     *
     * @return iterable<array-key, mixed>
     */
    public function tagged(string $tag): iterable
    {
        $this->joinAttributeTag($tag);

        return $this->advisingOnUnbound($this->inner->tagged($tag));
    }

    /**
     * The one service registered under $key in $tag; the rest of the tag is not
     * built. Throws naming the keys that exist when $key is not one of them.
     */
    public function taggedByKey(string $tag, string $key): mixed
    {
        $this->joinAttributeTag($tag);

        return UnboundDependencyAdvice::around(fn (): mixed => $this->inner->taggedByKey($tag, $key));
    }

    /**
     * The keys registered under $tag, in insertion order. Unkeyed entries
     * have no key and are not listed.
     *
     * @return list<string>
     */
    public function taggedKeys(string $tag): array
    {
        $this->joinAttributeTag($tag);

        return $this->inner->taggedKeys($tag);
    }

    /**
     * @param class-string $className
     *
     * @return list<string>
     */
    public function getDependencyTree(string $className): array
    {
        return $this->inner->getDependencyTree($className);
    }

    /**
     * The dependency graph as a tree, where {@see getDependencyTree()} returns the
     * same classes flattened and deduplicated. A cycle is marked and cut, not
     * thrown.
     *
     * @param class-string $className
     */
    public function dependencyGraph(string $className): DependencyNode
    {
        return $this->inner->dependencyGraph($className);
    }

    /**
     * Register a definition set from data: the counterpart of
     * `addBinding`/`addAlias`/`tag`.
     *
     * ```php
     * $container->load([
     *     LoggerInterface::class => FileLogger::class,
     *     'db.dsn' => ['value' => 'pgsql://localhost/app'],
     * ]);
     * ```
     *
     * Later keys override earlier ones; 'tags' accumulate. Returns the ids it
     * registered, aliases included, which cannot be read back off the container.
     *
     * @param array<array-key, mixed> $definitions
     * @param (callable(string):void)|null $onRegistered called per id, as each is registered
     *
     * @return list<string>
     */
    public function load(array $definitions, ?callable $onRegistered = null): array
    {
        return $this->inner->load($definitions, $this->afterEachDefinition($onRegistered));
    }

    /**
     * Load definitions from a '.php' file returning an array, or a '.json' file.
     *
     * The path is not rebased under the application root, so write it with
     * `__DIR__`. For YAML, use `$container->load(Yaml::parseFile('services.yaml'))`.
     *
     * @param (callable(string):void)|null $onRegistered called per id, as each is registered
     *
     * @throws \Gacela\Container\Exception\ContainerException when the file is
     *         missing, unreadable, of an unsupported type, or does not hold an array
     *
     * @return list<string>
     */
    public function loadFile(string $file, ?callable $onRegistered = null): array
    {
        return $this->inner->loadFile($file, $this->afterEachDefinition($onRegistered));
    }

    /**
     * @param class-string|list<class-string> $concrete
     */
    public function when(string|array $concrete): ContextualBindingBuilder
    {
        return $this->inner->when($concrete);
    }

    /**
     * @param list<class-string> $classNames
     *
     * @return CompiledPlans
     */
    public function compile(array $classNames): array
    {
        return $this->inner->compile($classNames);
    }

    /**
     * @param list<class-string> $classNames
     */
    public function writeCompiledCache(array $classNames, string $file, ?string $buildStamp = null): void
    {
        $this->inner->writeCompiledCache($classNames, $file, $buildStamp);
    }

    /**
     * Generate plain `new` expressions for the classes whose construction is
     * knowable ahead of time, taking the resolver off the path for them.
     *
     * @param list<class-string> $classNames
     *
     * @return list<class-string> the classes that were compiled
     */
    public function writeCompiledFactories(array $classNames, string $file, ?string $buildStamp = null): array
    {
        return $this->inner->writeCompiledFactories($classNames, $file, $buildStamp);
    }

    /**
     * What {@see writeCompiledFactories()} would make of these classes, and why
     * it refuses the ones it refuses. Writes nothing.
     *
     * @param list<class-string> $classNames
     */
    public function compileReport(array $classNames): CompilationReport
    {
        return $this->inner->compileReport($classNames);
    }

    /**
     * @param array<class-string, callable(): object> $factories
     */
    public function useCompiledFactories(array $factories): void
    {
        $this->inner->useCompiledFactories($factories);
    }

    /**
     * Defer construction until the instance is first used, without needing
     * `#[Lazy]` on a class you may not own.
     */
    public function lazy(string $abstract, string|callable|null $concrete = null): void
    {
        $this->inner->lazy($abstract, $concrete);
        $this->keepReplacement($abstract, $concrete);
    }

    /**
     * @deprecated since 2.12, use {@see stats()}. Version 3.0 of the container
     *             package removes it.
     *
     * @return StatsArray
     */
    public function getStats(): array
    {
        return $this->inner->getStats();
    }

    /**
     * The same counters as {@see getStats()}, as a typed object.
     */
    public function stats(): ContainerStats
    {
        $stats = $this->inner->stats();
        $stackIds = array_filter(
            array_map(strval(...), $this->inner->getRegisteredServices()),
            static fn (string $id): bool => str_starts_with($id, self::PLUGIN_STACK_PREFIX),
        );

        // The private id of a stack stands for its interface, which is counted:
        // once, however many of the two were read.
        $readTwice = array_filter(
            $stackIds,
            fn (string $id): bool => $this->inner->isFrozen($id) && $this->inner->isFrozen($this->publicIdOf($id)),
        );

        return $stackIds === [] ? $stats : new ContainerStats(
            registeredServices: $stats->registeredServices - count($stackIds),
            frozenServices: $stats->frozenServices - count($readTwice),
            factoryServices: $stats->factoryServices,
            bindings: $stats->bindings,
            cachedDependencies: $stats->cachedDependencies,
            processMemoryBytes: $stats->processMemoryBytes,
        );
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->has($offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        /** @var string $offset */
        $this->set($offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        /** @var string $offset */
        $this->remove($offset);
    }

    /**
     * PHP stores an array key such as `'404'` as the int `404`, and every id
     * declared in `gacela.php` is an array key first.
     *
     * @internal
     */
    public static function idOfKey(string|int $key): string
    {
        return (string) $key;
    }

    /**
     * The `#[AsListener]` members of the bootstrapped application.
     *
     * @internal read by the dispatcher on the first application event
     *
     * @return list<ListenerMember>
     */
    public static function attributeListeners(): array
    {
        return AttributeMembership::listeners(self::membershipScope(), self::attributeMembers(...));
    }

    /**
     * The `#[Plugin]`, `#[Tag]` and `#[AsListener]` members: from the cache file
     * when there is one, otherwise by scanning the module paths.
     *
     * @internal public for `debug:plugins`, which reports what the runtime reads
     *
     * @param bool $persist false for a reader that must not write, like a debug command
     */
    public static function attributeMembers(bool $persist = true): Members
    {
        $config = Config::getInstance();
        $setup = $config->getSetupGacela();
        $fileCacheEnabled = (new GacelaFileCache($config))->isEnabled();
        $cache = self::membershipCache($config);

        // Read only with file caching on: without it, a new or renamed
        // `#[Plugin]` class is seen on the next request.
        $members = $fileCacheEnabled ? $cache->read() : null;
        if ($members instanceof Members) {
            return $members;
        }

        $members = MembershipScanner::forPaths(
            $setup->getAppModulePaths(),
            $config->getAppRootDir(),
            $setup->getProjectNamespaces(),
            PackageDiscoveryRegistry::sources(),
            PackageDiscoveryRegistry::refusedDirectories(),
        )->members();

        // The way the class-name cache fills itself: with file caching on, only
        // the first process after a deploy pays for the scan.
        if ($fileCacheEnabled && $persist) {
            $cache->write($members);
        }

        return $members;
    }

    /**
     * Where a plugin stack is stored. Not the interface id itself, which may hold
     * one registered implementation.
     *
     * @internal
     */
    public static function pluginStackId(string $contract): string
    {
        return self::PLUGIN_STACK_PREFIX . $contract;
    }

    /**
     * Hooks and listeners know a stack by its interface.
     */
    private function publicIdOf(string $id): string
    {
        return str_starts_with($id, self::PLUGIN_STACK_PREFIX) ? substr($id, strlen(self::PLUGIN_STACK_PREFIX)) : $id;
    }

    /**
     * Once, to the first service under the id, which is what the container does
     * with an extension that waits for one.
     */
    private function applyOwnExtensions(string $id): void
    {
        foreach ($this->ownExtensions[$id] ?? [] as $extension) {
            try {
                $this->inner->extend($id, $extension);
            } catch (ContainerException $exception) {
                $refusals = [
                    ContainerException::instanceProtected($id)->getMessage(),
                    ContainerException::frozenInstanceExtend($id)->getMessage(),
                    ContainerException::instanceNotExtendable()->getMessage(),
                ];
                if (in_array($exception->getMessage(), $refusals, true)) {
                    throw $exception;
                }

                // Nothing is stored here to extend: a definition that only names
                // a class to build.
                return;
            }
        }

        unset($this->ownExtensions[$id]);
    }

    /**
     * Definitions do not go through {@see set()}.
     *
     * @param (callable(string):void)|null $onRegistered
     *
     * @return (callable(string):void)|null
     */
    private function afterEachDefinition(?callable $onRegistered): ?callable
    {
        if ($this->ownExtensions === [] && $this->replacements === []) {
            return $onRegistered;
        }

        return function (string $id) use ($onRegistered): void {
            $this->keepReplacement($id);
            $this->applyOwnExtensions($id);

            if ($onRegistered !== null) {
                $onRegistered($id);
            }
        };
    }

    /**
     * The interface of a plugin stack can have a service too, and only that one
     * is replaced: a closure may build the stack, so it is kept as one as well.
     */
    private function keepAsStack(string $id, Closure $closure): void
    {
        if (interface_exists($id, false) && !$this->provides(self::pluginStackId($id))) {
            $this->inner->set(self::pluginStackId($id), $closure);
        }
    }

    /**
     * A factory gives a new service for each read, and so does what replaces it.
     */
    private function replacementOf(string $id, mixed $instance): Closure
    {
        $replacement = $this->replacements[$id];
        if (!$instance instanceof Closure) {
            return $replacement;
        }

        $this->keepAsStack($id, $instance);

        return isset($this->factories[$instance])
            ? $this->inner->factory(static fn (self $container): mixed => $replacement($container))
            : $replacement;
    }

    /**
     * For what does not go through {@see set()}. A stored service also wins
     * over a class that is only bound.
     */
    private function keepReplacement(string $id, mixed $concrete = null): void
    {
        if (!isset($this->replacements[$id])) {
            return;
        }

        if ($concrete instanceof Closure) {
            $this->keepAsStack($id, $concrete);
        }

        // An alias is read before a service. One of itself hides nothing.
        $this->inner->alias($id, $id);

        try {
            $this->inner->set($id, $this->replacements[$id]);
        } catch (ContainerException $containerException) {
            // Read in this scope already, so the replacement is there, unless
            // the container calls an alias of itself a cycle.
            if (str_starts_with($containerException->getMessage(), 'Alias cycle')) {
                $this->keepReplacementUnderItsOwnId($id);
            }
        }
    }

    private function keepReplacementUnderItsOwnId(string $id): void
    {
        $ownId = self::REPLACEMENT_PREFIX . $id;
        $this->inner->alias($id, $ownId);

        if (!$this->inner->isFrozen($ownId)) {
            $this->inner->set($ownId, $this->replacements[$id]);
        }
    }

    private function idBehind(string $alias): string
    {
        $aliases = $this->aliases;
        while (isset($aliases[$alias])) {
            $target = $aliases[$alias];
            // Followed once, so aliases that point at each other end here.
            unset($aliases[$alias]);
            $alias = $target;
        }

        return $alias;
    }

    /**
     * Added on the first read of a tag, so an application that reads no tag never
     * loads the members. They follow what `gacela.php` tagged; `tag()` skips an id
     * already there.
     */
    private function joinAttributeTag(string $tag): void
    {
        $root = $this->attributeTagsRoot;
        if ($root !== $this) {
            $root?->joinAttributeTag($tag);

            return;
        }

        if (isset($this->attributeTagsJoined[$tag])) {
            return;
        }

        $classes = AttributeMembership::classesTagged($tag, self::membershipScope(), self::attributeMembers(...));
        if ($classes !== []) {
            $this->inner->tag($classes, $tag);
        }

        $this->attributeTagsJoined[$tag] = true;
    }

    /**
     * The cache file's path names what the members answer for: the application
     * root and a fingerprint of its module paths and namespaces.
     */
    private static function membershipScope(): string
    {
        return self::membershipCache(Config::getInstance())->path();
    }

    private static function membershipCache(Config $config): MembershipCache
    {
        $setup = $config->getSetupGacela();

        return MembershipCache::forScan($config->getCacheDir(), $config->getAppRootDir(), $setup->getAppModulePaths(), $setup->getProjectNamespaces(), PackageDiscoveryRegistry::sources(), PackageDiscoveryRegistry::refusedDirectories());
    }

    /**
     * Wrap an inner container this class did not build: the scope returned by
     * {@see createScope()}.
     */
    private function decorating(GacelaContainer $inner): self
    {
        $decorator = new self();
        $decorator->inner = $inner->withSelfReference($decorator);
        $decorator->afterResolvingHooks = $this->afterResolvingHooks;
        $decorator->aliases = $this->aliases;
        $decorator->attributeTagsRoot = $this->attributeTagsRoot;
        $decorator->replacements = $this->replacementsInScopes;

        return $decorator;
    }

    /**
     * A generator, because the tagged services are built while iterated: a
     * try around the call that returns them would catch nothing.
     *
     * @param iterable<array-key, mixed> $services
     *
     * @return iterable<array-key, mixed>
     */
    private function advisingOnUnbound(iterable $services): iterable
    {
        try {
            yield from $services;
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            throw UnboundDependencyAdvice::applyTo($dependencyNotFoundException);
        }
    }

    /**
     * The one place a Gacela configuration becomes a container, so the application
     * and pillar containers cannot differ. $announce is off for every container
     * after the first; see {@see forPillars()}.
     *
     * @param BindingsMap $bindings
     */
    private static function withContainerConfiguration(
        ContainerConfigurationInterface $containerConfig,
        array $bindings,
        bool $announce = true,
    ): self {
        $pluginStacks = $containerConfig->getPluginStacks();
        $servicesToExtend = $containerConfig->getServicesToExtend();
        $container = new self(
            $bindings,
            array_diff_key($servicesToExtend, $pluginStacks),
        );
        $container->attributeTagsRoot = $container;

        foreach (array_keys($bindings) as $id) {
            self::notifyBindingRegistered(self::idOfKey($id), $announce);
        }

        foreach ($containerConfig->getFactories() as $key => $factory) {
            $id = self::idOfKey($key);
            $container->set($id, $container->factory($factory));
            self::notifyBindingRegistered($id, $announce);
        }

        foreach ($containerConfig->getProtectedServices() as $key => $service) {
            $id = self::idOfKey($key);
            $container->set($id, $container->protect($service));
            self::notifyBindingRegistered($id, $announce);
        }

        foreach ((new AliasMap($containerConfig->getAliases()))->resolved() as $key => $id) {
            $alias = self::idOfKey($key);
            $container->alias($alias, $id);
            self::notifyBindingRegistered($alias, $announce);
        }

        foreach ($containerConfig->getContextualBindings() as $concrete => $needs) {
            /** @var mixed $implementation */
            foreach ($needs as $key => $implementation) {
                $abstract = self::idOfKey($key);
                /** @var class-string $concrete */
                $container->when($concrete)->needs($abstract)->give($implementation);
                self::notifyBindingRegistered($abstract, $announce);
            }
        }

        foreach ($containerConfig->getHandlerRegistries() as $registryKey => $handlers) {
            $container->set(
                self::idOfKey($registryKey),
                static fn (): LazyHandlerRegistry => new LazyHandlerRegistry($handlers, $container),
            );
        }

        // After the ids they name are registered, so a tagged binding is already
        // resolvable; before lazy services only because tagging never resolves.
        foreach ($containerConfig->getTags() as $tag => $ids) {
            $container->tag($ids, self::idOfKey($tag));
        }

        $container->afterResolvingHooks = $containerConfig->getAfterResolvingCallbacks();

        foreach ($containerConfig->getLazyServices() as $key => $lazyFactory) {
            $id = self::idOfKey($key);
            $container->set($id, $container->factory(static fn (): mixed => $lazyFactory($container)));
            self::notifyBindingRegistered($id, $announce);
        }

        // Last, so a definitions file overrides what the config declares with
        // method calls.
        $container->loadDefinitions($containerConfig->getDefinitions(), $announce);

        // After every id is known: the interface leads to its stack only while
        // nobody else registered that interface.
        foreach ($pluginStacks as $contract => $plugins) {
            $stackId = self::pluginStackId($contract);
            $container->set($stackId, static fn (): LazyPluginStack => new LazyPluginStack(
                $contract,
                AttributeMembership::pluginsOf($contract, $plugins, self::membershipScope(), self::attributeMembers(...)),
                $container,
            ));

            $isTaken = $container->provides($contract);
            if (!$isTaken) {
                // Past get(), which would announce the interface twice.
                $container->set($contract, static fn (): mixed => $container->inner->get($stackId));
            }

            foreach ($servicesToExtend[$contract] ?? [] as $extension) {
                $container->extend($isTaken ? $contract : $stackId, $extension);
            }
        }

        return $container;
    }

    /**
     * Apply the definition sources in the order they were declared, announcing
     * each id they register.
     *
     * @param DefinitionSources $sources
     */
    private function loadDefinitions(array $sources, bool $announce): void
    {
        if ($sources === []) {
            return;
        }

        // Guarded like every other dispatch site, so a container with no
        // listener does not pay for a per-id callback it will never use.
        $onRegistered = $announce && self::shouldDispatch(BindingRegisteredEvent::class)
            ? static fn (string $id): null => self::dispatchEvent(new BindingRegisteredEvent($id))
            : null;

        foreach ($sources as $definitions) {
            if (is_string($definitions)) {
                $this->loadFile($definitions, $onRegistered);
            } else {
                $this->load($definitions, $onRegistered);
            }
        }
    }

    /**
     * Run the hooks matching a freshly resolved instance, by `instanceof`, so a
     * hook registered on an interface covers every implementation.
     *
     * A hook that throws removes the instance, so the next caller is not served a
     * half-wired service. Its registration stays.
     */
    private function fireAfterResolving(string $id, mixed $instance): void
    {
        if (!is_object($instance)) {
            return;
        }

        foreach ($this->afterResolvingHooks as $key => $callbacks) {
            $hookId = self::idOfKey($key);
            if ($hookId !== $id && !$instance instanceof $hookId) {
                continue;
            }

            foreach ($callbacks as $callback) {
                try {
                    $callback($instance, $this);
                } catch (Throwable $exception) {
                    // Drops what was built and keeps the registration: a
                    // shared closure is built again, a factory is untouched.
                    $this->forget($id);

                    throw $exception;
                }
            }
        }
    }

    private static function notifyBindingRegistered(string $id, bool $announce): void
    {
        if ($announce && self::shouldDispatch(BindingRegisteredEvent::class)) {
            self::dispatchEvent(new BindingRegisteredEvent($id));
        }
    }
}
