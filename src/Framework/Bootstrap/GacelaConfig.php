<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap;

use Closure;
use Gacela\Container\ContextualBindingBuilder;
use Gacela\Framework\Bootstrap\Setup\GacelaConfigTransfer;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use Gacela\Framework\Config\ConfigReaderInterface;
use Gacela\Framework\Config\GacelaConfigBuilder\AppConfigBuilder;
use Gacela\Framework\Config\GacelaConfigBuilder\BindingsBuilder;
use Gacela\Framework\Config\GacelaConfigBuilder\SuffixTypesBuilder;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Config\Schema\ConfigType;
use Gacela\Framework\Dto\Schema\DtoSchema;
use Gacela\Framework\Dto\Schema\DtoType;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Event\Dispatcher\PsrEventDispatcherAdapter;
use Gacela\Framework\Event\GacelaEventInterface;
use Gacela\Framework\Health\HealthCheckRegistry;
use Gacela\Framework\Health\ModuleHealthCheckInterface;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;

use function array_key_exists;
use function is_array;
use function sprintf;

/**
 * @psalm-import-type BindingsMap from GacelaConfigFileInterface
 * @psalm-import-type ExternalServicesMap from BuilderConfigurationInterface
 * @psalm-import-type ServiceFactoryMap from ContainerConfigurationInterface
 * @psalm-import-type ServiceAliasMap from ContainerConfigurationInterface
 * @psalm-import-type ConfigKeyValues from SetupGacelaInterface
 * @psalm-import-type ServicesToExtendMap from ContainerConfigurationInterface
 * @psalm-import-type HandlerRegistriesMap from ContainerConfigurationInterface
 * @psalm-import-type PluginStacksMap from ContainerConfigurationInterface
 * @psalm-import-type ProviderServicesToExtendMap from ContainerConfigurationInterface
 * @psalm-import-type TagsMap from ContainerConfigurationInterface
 * @psalm-import-type AfterResolvingMap from ContainerConfigurationInterface
 * @psalm-import-type DefinitionSources from ContainerConfigurationInterface
 * @psalm-import-type ContextualBindingsMap from ContainerConfigurationInterface
 * @psalm-import-type SpecificListenerList from \Gacela\Framework\Event\Dispatcher\ConfigurableEventDispatcher
 * @psalm-import-type ConfigTypesMap from SetupGacelaInterface
 * @psalm-import-type DtoSchemaMap from SetupGacelaInterface
 */
final class GacelaConfig
{
    private readonly AppConfigBuilder $appConfigBuilder;

    private readonly SuffixTypesBuilder $suffixTypesBuilder;

    private readonly BindingsBuilder $bindingsBuilder;

    private ?bool $shouldResetInMemoryCache = null;

    private ?bool $fileCacheEnabled = null;

    private ?string $fileCacheDirectory = null;

    private ?EventDispatcherInterface $eventDispatcher = null;

    /** @var list<string> */
    private ?array $projectNamespaces = null;

    /** @var list<string> */
    private ?array $configDimensions = null;

    /** @var list<string> */
    private ?array $appModulePaths = null;

    /** @var list<string> */
    private ?array $dontDiscover = null;

    /** @var ConfigKeyValues */
    private ?array $configKeyValues = null;

    /** @var ?ConfigTypesMap */
    private ?array $configSchema = null;

    /** @var ?DtoSchemaMap */
    private ?array $dtoSchema = null;

    private ?bool $shouldValidateConfigSchemaOnBoot = null;

    private ?string $stubsDir = null;

    private ?bool $areEventListenersEnabled = null;

    /** @var list<callable> */
    private ?array $genericListeners = null;

    /** @var ?SpecificListenerList */
    private ?array $specificListeners = null;

    /** @var list<class-string> */
    private ?array $gacelaConfigsToExtend = null;

    /** @var list<class-string|callable> */
    private ?array $plugins = null;

    /** @var ServicesToExtendMap */
    private array $servicesToExtend = [];

    /** @var ProviderServicesToExtendMap */
    private array $providerServicesToExtend = [];

    /** @var ServiceFactoryMap */
    private array $factories = [];

    /** @var ServiceFactoryMap */
    private array $protectedServices = [];

    /** @var ServiceAliasMap */
    private array $aliases = [];

    /** @var ContextualBindingsMap */
    private array $contextualBindings = [];

    /** @var HandlerRegistriesMap */
    private array $handlerRegistries = [];

    /** @var PluginStacksMap */
    private array $pluginStacks = [];

    /** @var TagsMap */
    private array $tags = [];

    /** @var AfterResolvingMap */
    private array $afterResolvingCallbacks = [];

    /** @var ServiceFactoryMap */
    private array $lazyServices = [];

    /** @var DefinitionSources */
    private array $definitions = [];

    /**
     * @param ExternalServicesMap $externalServices
     */
    public function __construct(private array $externalServices = [])
    {
        $this->appConfigBuilder = new AppConfigBuilder();
        $this->suffixTypesBuilder = new SuffixTypesBuilder();
        $this->bindingsBuilder = new BindingsBuilder();
    }

    /**
     * Define 'config/*.php' as path, and 'config/local.php' as local path for the configuration.
     *
     * @return Closure(GacelaConfig):void
     */
    public static function defaultPhpConfig(): callable
    {
        return static function (self $config): void {
            $config->addAppConfig('config/*.php', 'config/local.php');
        };
    }

    /**
     * Define the path where the configuration will be stored.
     *
     * @param string $path define the path where Gacela will read all the config files
     * @param string $pathLocal define the path where Gacela will read the local config file
     * @param class-string<ConfigReaderInterface>|ConfigReaderInterface|null $reader Define the reader class which will read and parse the config files
     */
    public function addAppConfig(string $path, string $pathLocal = '', string|ConfigReaderInterface|null $reader = null): self
    {
        $this->appConfigBuilder->add($path, $pathLocal, $reader);

        return $this;
    }

    /**
     * Rebuild the merged config cache when these paths change, though no config
     * file did: for values your own code computes, such as a config class whose
     * output the cache stores.
     *
     * Pass a file, a glob like `src/Config/*.php`, or a directory. A directory
     * only notices files added or removed directly in it, not edits to them.
     * Paths are absolute (`phar://` included) or relative to the application root.
     *
     * A cache written on a miss checks them. One written by `cache:warm` does so
     * only when {@see enableVerifiedConfigCacheWarm()} is on.
     *
     * ```php
     * $config->addConfigCacheWatch('src/Config/*.php');
     * ```
     */
    public function addConfigCacheWatch(string ...$paths): self
    {
        foreach ($paths as $path) {
            $this->appConfigBuilder->watchForCache($path);
        }

        return $this;
    }

    /**
     * Make `cache:warm` write a merged config cache that checks its sources on
     * every hit, instead of a trusted one that serves an edit stale until
     * `cache:clear`. It costs a `stat` per source on each bootstrap.
     */
    public function enableVerifiedConfigCacheWarm(): self
    {
        $this->appConfigBuilder->verifyWarmedCache();

        return $this;
    }

    /**
     * Declare a class kind this project resolves by suffix, beyond the four
     * pillars.
     *
     * The finder then tries `Report\ReportExporter` and `Report\Exporter` through
     * the same rules and namespaces as a pillar. A suffix another kind already
     * claims is rejected here, at bootstrap.
     *
     * ```php
     * $config->addResolvableType('Exporter', AbstractExporter::class, ['Exporter', 'Feed']);
     * ```
     *
     * @param class-string|null $abstractClass the base a class of this kind extends
     * @param list<string> $suffixes defaults to the kind's own name
     */
    public function addResolvableType(string $kind, ?string $abstractClass = null, array $suffixes = []): self
    {
        $this->suffixTypesBuilder->declareType($kind, $abstractClass, $suffixes);

        return $this;
    }

    /**
     * Allow overriding gacela facade suffixes.
     */
    public function addSuffixTypeFacade(string $suffix): self
    {
        return $this->addResolvableType(ResolvableTypes::FACADE, null, [$suffix]);
    }

    /**
     * Allow overriding gacela factory suffixes.
     */
    public function addSuffixTypeFactory(string $suffix): self
    {
        return $this->addResolvableType(ResolvableTypes::FACTORY, null, [$suffix]);
    }

    /**
     * Allow overriding gacela config suffixes.
     */
    public function addSuffixTypeConfig(string $suffix): self
    {
        return $this->addResolvableType(ResolvableTypes::CONFIG, null, [$suffix]);
    }

    /**
     * Allow overriding gacela dependency provider suffixes.
     */
    public function addSuffixTypeProvider(string $suffix): self
    {
        return $this->addResolvableType(ResolvableTypes::PROVIDER, null, [$suffix]);
    }

    /**
     * Declare an environment variable that selects configuration, as `APP_ENV`
     * does.
     *
     * ```php
     * $config->addConfigDimension('APP_REGION');
     * $config->addConfigDimension('APP_TENANT');
     * ```
     *
     * With `APP_ENV=prod APP_REGION=eu`, `config/*.php` is read, then
     * `config/*-prod.php`, then `config/*-prod-eu.php`, and the more specific file
     * wins. The chain follows declaration order and ends at the first variable
     * that is unset: with no region, the tenant is not consulted.
     *
     * `config/*.php` also matches `app-prod.php`. A file named after another match
     * plus one or more `-<segment>` parts is that file's layer, so it is left out
     * of the base. {@see \Gacela\Framework\Config\EnvironmentLayer}
     *
     * A value may contain only letters, digits, `_`, `.` and `-`, because it
     * becomes part of a glob pattern and a cache filename. Anything else is
     * refused at bootstrap.
     */
    public function addConfigDimension(string $environmentVariable): self
    {
        $this->configDimensions[] = $environmentVariable;

        return $this;
    }

    /**
     * Bind a class or interface name, so autowiring can fill a constructor
     * parameter of that type: in a nested dependency, a module's services, or a
     * Facade, Factory, Config or Provider.
     *
     * The key may also be any container id, such as `'app.clock'`. Autowiring
     * never matches one; read it back with `get($id)`, like {@see addLazy()}.
     *
     * Loses to `gacela.php`, to {@see addLazy()} on the same id, and to a module
     * Provider inside that module: see "Which registration wins" in
     * docs/container-configuration.md.
     *
     * @param class-string|object|callable $value
     */
    public function addBinding(string $key, string|object|callable $value): self
    {
        $this->bindingsBuilder->bind($key, $value);

        return $this;
    }

    /**
     * Bind a key only when this config instance has not bound it yet, so a plugin
     * can register a default that the application overrides.
     *
     * `extendGacelaConfig()` classes share the instance and see what the
     * application bound. Separate sources do not: `gacela.php` merges onto the
     * bootstrap closure, so a conditional binding there still replaces an
     * unconditional one in the closure.
     *
     * @param class-string|object|callable $value
     */
    public function addBindingIf(string $key, string|object|callable $value): self
    {
        $this->bindingsBuilder->bindIf($key, $value);

        return $this;
    }

    /**
     * Useful to pass services while bootstrapping Gacela to the gacela.php config file.
     *
     * @param class-string|object|callable $value
     */
    public function addExternalService(string $key, string|object|callable $value): self
    {
        $this->externalServices[$key] = $value;

        return $this;
    }

    /**
     * Get an external service from its defined key, previously added using `addExternalService()`.
     *
     * @return class-string|object|callable
     */
    public function getExternalService(string $key): string|object|callable
    {
        if (!array_key_exists($key, $this->externalServices)) {
            $availableKeys = $this->externalServices === []
                ? 'none'
                : implode(', ', array_keys($this->externalServices));

            throw new InvalidArgumentException(
                sprintf('External service "%s" not found. Available keys: %s', $key, $availableKeys),
            );
        }

        return $this->externalServices[$key];
    }

    /**
     * Reset the in-memory caches, the locator and its instances included, as part
     * of this bootstrap. Anything that bootstraps again in the same process needs
     * it, or the previous boot's services are served.
     */
    public function resetInMemoryCache(): self
    {
        $this->shouldResetInMemoryCache = true;

        return $this;
    }

    /**
     * Shortcut to setFileCache(true)
     *
     * `$dir` is relative to the application root, and a leading `/` does not
     * escape it: `'/var/cache'` writes to `{appRoot}/var/cache`. Only a path
     * already inside the root and a Windows drive-letter path are taken as given.
     * For a directory outside the project use `GACELA_CACHE_DIR`, which is read
     * first and taken verbatim.
     */
    public function enableFileCache(?string $dir = null): self
    {
        return $this->setFileCache(true, $dir);
    }

    /**
     * Define whether the file cache flag is enabled,
     * and the file cache directory.
     */
    public function setFileCache(bool $enabled, ?string $dir = null): self
    {
        $this->fileCacheEnabled = $enabled;
        $this->fileCacheDirectory = $dir;

        return $this;
    }

    /**
     * Define a list of project namespaces.
     *
     * @param list<string> $list
     */
    public function setProjectNamespaces(array $list): self
    {
        $this->projectNamespaces = $list;

        return $this;
    }

    /**
     * Restrict which directories are scanned for application modules (used by
     * console commands: list:modules, debug:modules, cache:warm, doctor).
     *
     * Paths are absolute or relative to the application root. Missing paths are
     * skipped with a warning at scan time. When unset, the entire application root
     * is scanned.
     *
     * @param list<string> $paths
     */
    public function setAppModulePaths(array $paths): self
    {
        $this->appModulePaths = $paths;

        return $this;
    }

    /**
     * Refuse the Gacela configuration an installed package declares in its
     * `composer.json` under `extra.gacela.config`.
     *
     * A discovered config is arbitrary PHP that runs during `Gacela::bootstrap()`.
     * The file of a package named here is never read.
     *
     * ```php
     * $config->dontDiscover(['acme/legacy-invoicing']);
     * $config->dontDiscover(['*']); // no package config is read at all
     * ```
     *
     * Names are Composer package names, matched exactly. `'*'` refuses every
     * package, including ones installed later. Repeated calls add to the list.
     *
     * Read from the bootstrap closure and from `gacela.php`, and merged across
     * both. It has no effect in `gacela-{env}.php`, which is merged after the
     * packages have run; `doctor` reports one written there.
     *
     * @param list<string> $packages
     */
    public function dontDiscover(array $packages): self
    {
        $this->dontDiscover = array_values(array_unique([...$this->dontDiscover ?? [], ...$packages]));

        return $this;
    }

    /**
     * Add/replace an existent configuration key with a specific value.
     */
    public function addAppConfigKeyValue(string $key, mixed $value): self
    {
        $this->configKeyValues ??= [];
        $this->configKeyValues[$key] = $value;

        return $this;
    }

    /**
     * Add/replace a list of existent configuration keys with a specific value.
     *
     * @param ConfigKeyValues $config
     */
    public function addAppConfigKeyValues(array $config): self
    {
        $this->configKeyValues = array_replace($this->configKeyValues ?? [], $config);

        return $this;
    }

    /**
     * Declare what the application's configuration is supposed to contain.
     *
     * ```php
     * $config->declareConfigSchema([
     *     'db.dsn'  => ConfigType::string()->required(),
     *     'retries' => ConfigType::int()->default(3),
     * ]);
     * ```
     *
     * `validate:config` and `doctor` check it; booting does not, unless
     * {@see validateConfigSchemaOnBoot()} is on. Declared defaults are always
     * applied. Repeated declarations merge per key and the later one wins.
     *
     * @param ConfigTypesMap $schema
     */
    public function declareConfigSchema(array $schema): self
    {
        $this->configSchema = array_replace($this->configSchema ?? [], $schema);

        return $this;
    }

    /**
     * Declare a data shape, by the class it generates.
     *
     * ```php
     * $config->declareDtoSchema(App\Checkout\Order::class, [
     *     'reference'  => DtoType::string()->required(),
     *     'total'      => DtoType::int()->required()->describe('order total in cents'),
     *     'couponCode' => DtoType::string(),
     * ]);
     * ```
     *
     * `vendor/bin/gacela dto:generate` writes the class: final, typed getters,
     * `with*()` copies, `toArray()` and `fromArray()`. Nothing is generated while
     * booting. The file goes where your composer `autoload` looks for that
     * namespace, so no extra autoloader is needed.
     *
     * Several declarations of one class are combined, so a project can add
     * properties to a packaged shape. Redeclaring a property differently throws,
     * because the first declarer's code reads the same generated class.
     *
     * @param class-string|string $className
     * @param array<string, DtoType> $properties
     */
    public function declareDtoSchema(string $className, array $properties): self
    {
        $this->dtoSchema = DtoSchema::merge($this->dtoSchema ?? [], [$className => $properties]);

        return $this;
    }

    /**
     * Check the declared schema on every bootstrap, and fail there. Meant for
     * local development: in production, run `validate:config` before the deploy.
     */

    public function validateConfigSchemaOnBoot(bool $enabled = true): self
    {
        $this->shouldValidateConfigSchemaOnBoot = $enabled;

        return $this;
    }

    /**
     * Where `stubs:publish` writes the scaffolder's templates, and where
     * `make:module`/`make:file` look before falling back to the built-in ones.
     *
     * Absolute, or relative to the application root. Defaults to `stubs/gacela`.
     */
    public function setStubsDir(string $dir): self
    {
        $this->stubsDir = $dir;

        return $this;
    }

    /**
     * Replace the dispatcher entirely, to send Gacela's events to the bus the
     * application already has, or to decide in `hasListeners()` which events are
     * worth creating.
     *
     * A `Psr\EventDispatcher\EventDispatcherInterface` is wrapped in
     * {@see \Gacela\Framework\Event\Dispatcher\PsrEventDispatcherAdapter}. PSR-14
     * cannot be asked what it listens to, so every event is then created.
     *
     * {@see disableEventListeners()} does not affect a dispatcher set here: it only
     * governs the one Gacela would build.
     */
    public function setEventDispatcher(EventDispatcherInterface|PsrEventDispatcherInterface $eventDispatcher): self
    {
        $this->eventDispatcher = PsrEventDispatcherAdapter::wrap($eventDispatcher);

        return $this;
    }

    /**
     * Do not dispatch any event in the application.
     */

    public function disableEventListeners(): self
    {
        $this->areEventListenersEnabled = false;

        return $this;
    }

    /**
     * Register a generic listener when any event happens.
     * The callable argument must be the type `GacelaEventInterface`.
     *
     * @param callable(GacelaEventInterface):void $listener
     */
    public function registerGenericListener(callable $listener): self
    {
        $this->genericListeners ??= [];
        $this->genericListeners[] = $listener;

        return $this;
    }

    /**
     * Register a listener when some event happens.
     *
     * It runs for that event class and for every event that extends or implements
     * it: `AbstractGacelaClassResolverEvent::class` covers all resolver events, and
     * `GacelaEventInterface::class` covers every event, like
     * {@see registerGenericListener()} but with a callable static analysis can
     * check.
     *
     * @template T of GacelaEventInterface
     *
     * @param class-string<T> $event
     * @param callable(T):void $listener
     */
    public function registerSpecificListener(string $event, callable $listener): self
    {
        $this->specificListeners[] = [$event, $listener];

        return $this;
    }

    /**
     * Wrap a service wherever it is registered, a module Provider included.
     *
     * If the application also registers the id, only the application's service is
     * extended. An `addBinding()` is never extended, because it stores no service.
     * See "Which registration wins" in docs/container-configuration.md, and
     * {@see extendProviderService()} to wrap it in one module only.
     *
     * ```php
     * $config->extendService(
     *     'app.mailer',
     *     static fn (Mailer $mailer, Container $container): Mailer => new LoggingMailer($mailer),
     * );
     * ```
     *
     * The closure receives the current service and the container, and may
     * return a replacement or mutate in place, the same contract as
     * `Container::extend()`.
     */
    public function extendService(string $id, Closure $service): self
    {
        $this->servicesToExtend[$id] ??= [];
        $this->servicesToExtend[$id][] = $service;

        return $this;
    }

    /**
     * Wrap a service as one Provider registers it, leaving every other module that
     * uses the same id alone. {@see extendService()} wraps the id everywhere.
     *
     * ```php
     * $config->extendProviderService(
     *     CatalogProvider::class,
     *     CatalogProvider::PRICE_FORMATTER,
     *     static fn (PriceFormatter $formatter, Container $container): PriceFormatter
     *         => new RoundingPriceFormatter($formatter),
     * );
     * ```
     *
     * The closure receives the service and the module's container, and may return
     * a replacement or mutate in place, the same contract as
     * `Container::extend()`. `doctor` reports an id the Provider never registers.
     *
     * @param class-string $providerClass
     */
    public function extendProviderService(string $providerClass, string $id, Closure $service): self
    {
        $this->providerServicesToExtend[$providerClass][$id] ??= [];
        $this->providerServicesToExtend[$providerClass][$id][] = $service;

        return $this;
    }

    /**
     * Run a callback on a resolved instance, receiving the instance and the
     * container. Callbacks run in registration order.
     *
     * Fires once per resolution, not once per instance: a shared instance fetched
     * three times runs the callback three times. Keep it idempotent, such as
     * setting a property; appending to a collection would repeat.
     *
     * ```php
     * $config->afterResolving(
     *     LoggerAwareInterface::class,
     *     static fn (LoggerAwareInterface $s) => $s->setLogger($logger),
     * );
     * ```
     *
     * `$id` is matched against the resolved instance, so naming an interface
     * covers every implementation. To replace the instance instead, use
     * {@see extendService()}.
     *
     * Fires on `get()`, `getOrFail()` and `make()`, not for a class autowired as a
     * nested constructor dependency. A callback that throws removes the instance
     * from the container.
     *
     * @param string $id a concrete class, or an interface every implementation of which should match
     * @param Closure $callback receives (object $instance, Container $container)
     */
    public function afterResolving(string $id, Closure $callback): self
    {
        $this->afterResolvingCallbacks[$id] ??= [];
        $this->afterResolvingCallbacks[$id][] = $callback;

        return $this;
    }

    /**
     * Register a factory service that creates a new instance on each call.
     *
     * Reachable from every container with `get($id)`, or through
     * `getProvidedDependency()`. Autowiring never reads it: to fill a constructor
     * parameter use {@see addBinding()} or {@see loadDefinitions()}.
     */
    public function addFactory(string $id, Closure $factory): self
    {
        $this->factories[$id] = $factory;

        return $this;
    }

    /**
     * Register a closure as a value: the container hands back the closure itself,
     * never calls it, and it cannot be extended.
     *
     * Reachable by id from every container, but never injected into a constructor;
     * see {@see addFactory()}.
     */
    public function addProtected(string $id, Closure $service): self
    {
        $this->protectedServices[$id] = $service;

        return $this;
    }

    /**
     * Create an alias, a second id for a service.
     *
     * `get($alias)` answers the same in every container. Autowiring does not look
     * here, because it matches a parameter by type; see {@see addFactory()}.
     */
    public function addAlias(string $alias, string $id): self
    {
        $this->aliases[$alias] = $id;

        return $this;
    }

    /**
     * Register a service that is only instantiated when first accessed.
     *
     * ```php
     * $config->addLazy(ExpensiveService::class, function(ContainerInterface $c) {
     *     return new ExpensiveService($c->get(Dependency::class));
     * });
     * ```
     *
     * Reachable from every container with `get($id)`. Autowiring never reads it;
     * see {@see addFactory()}.
     *
     * Loses to `gacela.php` and to a module Provider inside that module, and
     * with {@see extendService()} on the same id that module gets the Provider's
     * value unextended: see "Which registration wins" in
     * docs/container-configuration.md.
     *
     * @param string $id The service identifier
     * @param Closure $factory The factory closure that creates the service when needed
     */
    public function addLazy(string $id, Closure $factory): self
    {
        $this->lazyServices[$id] = $factory;

        return $this;
    }

    /**
     * Register a set of bindings from data rather than from method calls.
     *
     * Pass the definitions inline, or the path of a '.php' file returning an
     * array or a '.json' file holding an object:
     *
     * ```php
     * $config->loadDefinitions([
     *     LoggerInterface::class => FileLogger::class,
     *     Database::class => ['singleton' => DatabasePool::class],
     *     'db.dsn' => ['value' => 'pgsql://localhost/app'],
     * ]);
     * $config->loadDefinitions(__DIR__ . '/services.json');
     * ```
     *
     * They reach every container, like {@see addBinding()}. For definitions local
     * to one module call `Container::load()` in its Provider.
     *
     * Sources are applied in the order declared, after the imperative
     * registrations. A later source overrides an earlier one, and any source
     * overrides `addBinding()`. Tags accumulate instead.
     *
     * The path is not rebased under the application root, so write it with
     * `__DIR__`. A missing or unparsable file throws. For YAML, pass
     * `Yaml::parseFile('services.yaml')` as the array.
     *
     * @param string|array<array-key, mixed> $definitions a definitions array, or the path of a '.php'/'.json' file holding one
     */
    public function loadDefinitions(string|array $definitions): self
    {
        $this->definitions[] = $definitions;

        return $this;
    }

    /**
     * Bind a different implementation depending on the class that asks for it.
     *
     * ```php
     * $config->when(UserController::class)
     *     ->needs(LoggerInterface::class)
     *     ->give(FileLogger::class);
     * ```
     *
     * @param class-string|list<class-string> $concrete The class(es) that need the binding
     */
    public function when(string|array $concrete): ContextualBindingBuilder
    {
        $builder = new ContextualBindingBuilder($this->contextualBindings);
        $builder->when($concrete);

        return $builder;
    }

    /**
     * Declare a dispatch table. `$registryKey` resolves to a
     * {@see \Gacela\Framework\Plugins\HandlerRegistry} that builds each handler
     * through the container on first access. Handlers cannot be added after boot.
     *
     * Repeated calls for one registry add to it, and a dispatch key given twice
     * keeps the last handler.
     *
     * @param string $registryKey identifier under which the registry is resolved (typically an interface/class name)
     * @param array<string|int,class-string> $handlers map of dispatch key to handler class
     */
    public function addHandlerRegistry(string $registryKey, array $handlers): self
    {
        $this->handlerRegistries[$registryKey] = array_replace($this->handlerRegistries[$registryKey] ?? [], $handlers);

        return $this;
    }

    /**
     * Declare an extension point: every implementation of one interface, in
     * declaration order, read as a typed
     * {@see \Gacela\Framework\Plugins\PluginStack} through
     * `AbstractFactory::getPluginStack()`.
     *
     * ```php
     * $config->addPluginStack(InvoiceDecorator::class, [
     *     AddVatBreakdownDecorator::class,
     *     AddPaymentTermsDecorator::class,
     * ]);
     * ```
     *
     * Repeated calls append, so another config source can contribute to the stack.
     * A class already in it keeps its first position. An entry that does not
     * implement the interface fails when the stack first resolves it.
     *
     * Use {@see addHandlerRegistry()} for one implementation per key, and
     * {@see tag()} for an untyped group.
     *
     * @param class-string $contract
     * @param list<class-string> $plugins
     */
    public function addPluginStack(string $contract, array $plugins): self
    {
        $this->pluginStacks[$contract] = array_values(array_unique([
            ...$this->pluginStacks[$contract] ?? [],
            ...$plugins,
        ]));

        return $this;
    }

    /**
     * Group service ids under a label, so a module can ask for every service
     * tagged X without knowing who registered them. `Container::tagged($tag)`
     * builds each one lazily, in the order it was tagged.
     *
     * ```php
     * $config->tag([EmailValidator::class, SmsValidator::class], 'validators');
     *
     * // in a Provider
     * $container->set('validators', static fn (Container $c) => $c->tagged('validators'));
     * ```
     *
     * A tag declared here reaches every module's container. `Container::tag()` in
     * a Provider stays local to that module.
     *
     * Repeated calls add to the tag, and an id tagged twice is yielded once. For
     * one handler per key use {@see addHandlerRegistry()}. See
     * docs/getting-a-dependency.md.
     *
     * @param string|list<string> $ids one identifier, or several, to put under the tag
     * @param string $tag the label the group is resolved by
     */
    public function tag(string|array $ids, string $tag): self
    {
        foreach (is_array($ids) ? $ids : [$ids] as $id) {
            $this->tags[$tag][] = $id;
        }

        return $this;
    }

    /**
     * Add an invokable class that receives this GacelaConfig and extends it.
     *
     * ```
     * __invoke(GacelaConfig $config): void
     * ```
     *
     * @param class-string $className
     */
    public function extendGacelaConfig(string $className): self
    {
        $this->gacelaConfigsToExtend ??= [];
        $this->gacelaConfigsToExtend[] = $className;

        return $this;
    }

    /**
     * @param list<class-string> $list
     */
    public function extendGacelaConfigs(array $list): self
    {
        $this->gacelaConfigsToExtend = array_merge($this->gacelaConfigsToExtend ?? [], $list);

        return $this;
    }

    /**
     * @param class-string|callable $plugin
     */
    public function addPlugin(string|callable $plugin): self
    {
        $this->plugins ??= [];
        $this->plugins[] = $plugin;

        return $this;
    }

    /**
     * @param list<class-string|callable> $list
     */
    public function addPlugins(array $list): self
    {
        $this->plugins = array_merge($this->plugins ?? [], $list);

        return $this;
    }

    /**
     * Register a module health check to be executed by the Doctor command.
     *
     * @param class-string<ModuleHealthCheckInterface>|ModuleHealthCheckInterface $check
     */
    public function addHealthCheck(string|ModuleHealthCheckInterface $check): self
    {
        HealthCheckRegistry::register($check);

        return $this;
    }

    /**
     * @internal
     */
    public function toTransfer(): GacelaConfigTransfer
    {
        return new GacelaConfigTransfer(
            $this->appConfigBuilder,
            $this->suffixTypesBuilder,
            $this->bindingsBuilder,
            $this->externalServices,
            $this->shouldResetInMemoryCache,
            $this->fileCacheEnabled,
            $this->fileCacheDirectory,
            $this->projectNamespaces,
            $this->configDimensions,
            $this->appModulePaths,
            $this->dontDiscover,
            $this->configKeyValues,
            $this->genericListeners,
            $this->specificListeners,
            $this->areEventListenersEnabled,
            $this->gacelaConfigsToExtend,
            $this->plugins,
            $this->servicesToExtend,
            $this->providerServicesToExtend,
            $this->factories,
            $this->protectedServices,
            $this->aliases,
            $this->contextualBindings,
            $this->handlerRegistries,
            $this->pluginStacks,
            $this->lazyServices,
            $this->tags,
            $this->afterResolvingCallbacks,
            $this->definitions,
            $this->configSchema,
            $this->shouldValidateConfigSchemaOnBoot,
            $this->stubsDir,
            $this->dtoSchema,
            $this->eventDispatcher,
        );
    }

}
