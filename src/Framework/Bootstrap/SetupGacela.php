<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap;

use Closure;
use Gacela\Framework\Bootstrap\Setup\BuilderExecutor;
use Gacela\Framework\Bootstrap\Setup\GacelaConfigExtender;
use Gacela\Framework\Bootstrap\Setup\Properties;
use Gacela\Framework\Bootstrap\Setup\PropertyChangeTracker;
use Gacela\Framework\Bootstrap\Setup\PropertyMerger;
use Gacela\Framework\Bootstrap\Setup\SetupInitializer;
use Gacela\Framework\Bootstrap\Setup\SetupMerger;
use Gacela\Framework\Config\GacelaConfigBuilder\AppConfigBuilder;
use Gacela\Framework\Config\GacelaConfigBuilder\BindingsBuilder;
use Gacela\Framework\Config\GacelaConfigBuilder\SuffixTypesBuilder;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Config\Schema\ConfigType;
use Gacela\Framework\Dto\Schema\DtoType;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Event\Dispatcher\EventDispatcherProvider;
use Gacela\Framework\Event\Dispatcher\PsrEventDispatcherAdapter;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use RuntimeException;

use function is_callable;
use function sprintf;
use function str_replace;

/**
 * @psalm-suppress ArgumentTypeCoercion,MixedArgumentTypeCoercion
 *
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
 * @psalm-import-type SpecificListenersMap from \Gacela\Framework\Event\Dispatcher\ConfigurableEventDispatcher
 * @psalm-import-type SpecificListenerList from \Gacela\Framework\Event\Dispatcher\ConfigurableEventDispatcher
 * @psalm-import-type ConfigTypesMap from SetupGacelaInterface
 * @psalm-import-type DtoSchemaMap from SetupGacelaInterface
 */
final class SetupGacela extends AbstractSetupGacela
{
    private readonly Properties $properties;

    private readonly PropertyChangeTracker $changeTracker;

    private readonly BuilderExecutor $builderExecutor;

    private readonly PropertyMerger $propertyMerger;

    /**
     * The `gacela.php` this setup was built from, when it was built from one.
     *
     * Bootstrap reads that file to make this object, and the config-file
     * factory used to read it a second time to make its own. Everything the
     * project declared then arrived twice -- two config items for one
     * `addAppConfig()`, and a plugin declared once running twice, since a
     * plugin cannot be deduplicated the way a plugin *stack* is. Naming the
     * source is what lets the second read be skipped.
     */
    private string $sourceFilePath = '';

    public function __construct()
    {
        $this->properties = new Properties();
        $this->changeTracker = new PropertyChangeTracker();
        $this->builderExecutor = new BuilderExecutor($this->properties);
        $this->propertyMerger = new PropertyMerger($this);
    }

    public static function fromFile(string $gacelaFilePath): self
    {
        if (!is_file($gacelaFilePath)) {
            throw new RuntimeException(sprintf("Invalid file path: '%s'", $gacelaFilePath));
        }

        /** @var callable(GacelaConfig):void|null $setupGacelaFileFn */
        $setupGacelaFileFn = include $gacelaFilePath;
        if (!is_callable($setupGacelaFileFn)) {
            return new self();
        }

        $setup = self::fromCallable($setupGacelaFileFn);
        $setup->sourceFilePath = $gacelaFilePath;

        return $setup;
    }

    public function wasBuiltFrom(string $gacelaFilePath): bool
    {
        return $this->sourceFilePath !== ''
            && $this->normalizedSourcePath($this->sourceFilePath) === $this->normalizedSourcePath($gacelaFilePath);
    }

    /**
     * @param callable(GacelaConfig):void $setupGacelaFileFn
     */
    public static function fromCallable(callable $setupGacelaFileFn): self
    {
        $gacelaConfig = new GacelaConfig();
        $setupGacelaFileFn($gacelaConfig);

        return self::fromGacelaConfig($gacelaConfig);
    }

    public static function fromGacelaConfig(GacelaConfig $gacelaConfig): self
    {
        (new GacelaConfigExtender())->extend($gacelaConfig);

        $dto = $gacelaConfig->toTransfer();
        $setup = new self();

        return (new SetupInitializer($setup))->initializeFromTransfer($dto);
    }

    /**
     * @param ExternalServicesMap $array
     */
    public function setExternalServices(?array $array): self
    {
        $this->markPropertyAsChanged(self::externalServices, $array !== null);
        $this->properties->externalServices = $array; // No default fallback for external services

        return $this;
    }

    public function setAppConfigBuilder(AppConfigBuilder $builder): self
    {
        $this->properties->appConfigBuilder = $builder;

        return $this;
    }

    public function setSuffixTypesBuilder(SuffixTypesBuilder $builder): self
    {
        $this->properties->suffixTypesBuilder = $builder;

        return $this;
    }

    public function setBindingsBuilder(BindingsBuilder $builder): self
    {
        $this->properties->bindingsBuilder = $builder;

        return $this;
    }

    /**
     * @param callable(AppConfigBuilder):void $callable
     */
    public function setAppConfigFn(callable $callable): self
    {
        $this->properties->appConfigFn = $callable;

        return $this;
    }

    #[Override]
    public function buildAppConfig(AppConfigBuilder $builder): AppConfigBuilder
    {
        $builder = parent::buildAppConfig($builder);

        return $this->builderExecutor->buildAppConfig($builder);
    }

    /**
     * @param callable(BindingsBuilder,array<string,mixed>):void $callable
     */
    public function setBindingsFn(callable $callable): self
    {
        $this->properties->bindingsFn = $callable;

        return $this;
    }

    /**
     * Define the mapping between interfaces and concretions, so Gacela services will auto-resolve them automatically.
     *
     * @param ExternalServicesMap $externalServices
     */
    #[Override]
    public function buildBindings(
        BindingsBuilder $builder,
        array $externalServices,
    ): BindingsBuilder {
        $builder = parent::buildBindings($builder, $externalServices);

        return $this->builderExecutor->buildBindings($builder, $externalServices);
    }

    /**
     * @param callable(SuffixTypesBuilder):void $callable
     */
    public function setSuffixTypesFn(callable $callable): self
    {
        $this->properties->suffixTypesFn = $callable;

        return $this;
    }

    /**
     * Allow overriding gacela resolvable types.
     */
    #[Override]
    public function buildSuffixTypes(SuffixTypesBuilder $builder): SuffixTypesBuilder
    {
        $builder = parent::buildSuffixTypes($builder);

        return $this->builderExecutor->buildSuffixTypes($builder);
    }

    /**
     * @return ExternalServicesMap
     */
    #[Override]
    public function externalServices(): array
    {
        return $this->properties->externalServices ?? parent::externalServices();
    }

    public function setShouldResetInMemoryCache(?bool $flag): self
    {
        $this->properties->shouldResetInMemoryCache = $this->setPropertyWithTracking(
            self::shouldResetInMemoryCache,
            $flag,
            self::DEFAULT_SHOULD_RESET_IN_MEMORY_CACHE,
        );

        return $this;
    }

    public function shouldResetInMemoryCache(): bool
    {
        return $this->properties->shouldResetInMemoryCache ?? self::DEFAULT_SHOULD_RESET_IN_MEMORY_CACHE;
    }

    public function isFileCacheEnabled(): bool
    {
        return $this->properties->fileCacheEnabled ?? self::DEFAULT_FILE_CACHE_ENABLED;
    }

    public function getFileCacheDirectory(): string
    {
        return $this->properties->fileCacheDirectory ?? '';
    }

    public function setFileCacheDirectory(?string $dir): self
    {
        $this->properties->fileCacheDirectory = $this->setPropertyWithTracking(
            self::fileCacheDirectory,
            $dir,
            self::DEFAULT_FILE_CACHE_DIRECTORY,
        );

        return $this;
    }

    /**
     * @param ?list<string> $list
     */
    public function setProjectNamespaces(?array $list): self
    {
        $this->properties->projectNamespaces = $this->setPropertyWithTracking(
            self::projectNamespaces,
            $list,
            self::DEFAULT_PROJECT_NAMESPACES,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?list<string> $list
     */
    public function setConfigDimensions(?array $list): self
    {
        $this->properties->configDimensions = $this->setPropertyWithTracking(
            self::configDimensions,
            $list,
            self::DEFAULT_CONFIG_DIMENSIONS,
        );

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getConfigDimensions(): array
    {
        return $this->properties->configDimensions ?? self::DEFAULT_CONFIG_DIMENSIONS;
    }

    /**
     * @return list<string>
     */
    public function getProjectNamespaces(): array
    {
        return $this->properties->projectNamespaces ?? self::DEFAULT_PROJECT_NAMESPACES;
    }

    /**
     * @param ?list<string> $paths
     */
    public function setAppModulePaths(?array $paths): self
    {
        $this->properties->appModulePaths = $this->setPropertyWithTracking(
            self::appModulePaths,
            $paths,
            self::DEFAULT_APP_MODULE_PATHS,
        );

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAppModulePaths(): array
    {
        return $this->properties->appModulePaths ?? self::DEFAULT_APP_MODULE_PATHS;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?list<string> $packages
     */
    public function setDontDiscover(?array $packages): self
    {
        $this->properties->dontDiscover = $this->setPropertyWithTracking(
            self::dontDiscover,
            $packages,
            self::DEFAULT_DONT_DISCOVER,
        );

        return $this;
    }

    /**
     * The packages whose declared Gacela config must not be read.
     *
     * @return list<string>
     */
    public function getDontDiscover(): array
    {
        return $this->properties->dontDiscover ?? self::DEFAULT_DONT_DISCOVER;
    }

    /**
     * @return ConfigKeyValues
     */
    public function getConfigKeyValues(): array
    {
        return $this->properties->configKeyValues ?? self::DEFAULT_CONFIG_KEY_VALUES;
    }

    /**
     * @return ConfigTypesMap
     */
    #[Override]
    public function getConfigSchema(): array
    {
        return $this->properties->configSchema ?? self::DEFAULT_CONFIG_SCHEMA;
    }

    #[Override]
    public function shouldValidateConfigSchemaOnBoot(): bool
    {
        return $this->properties->shouldValidateConfigSchemaOnBoot ?? self::DEFAULT_VALIDATE_CONFIG_SCHEMA_ON_BOOT;
    }

    #[Override]
    public function getStubsDir(): string
    {
        return $this->properties->stubsDir ?? self::DEFAULT_STUBS_DIR;
    }

    public function setStubsDir(?string $dir): self
    {
        $this->properties->stubsDir = $this->setPropertyWithTracking(
            self::stubsDir,
            $dir,
            self::DEFAULT_STUBS_DIR,
        );

        return $this;
    }

    /**
     * @return DtoSchemaMap
     */
    public function getDtoSchema(): array
    {
        return $this->properties->dtoSchema ?? self::DEFAULT_DTO_SCHEMA;
    }

    /**
     * @param ?DtoSchemaMap $dtoSchema
     */
    public function setDtoSchema(?array $dtoSchema): self
    {
        $this->properties->dtoSchema = $this->setPropertyWithTracking(
            self::dtoSchema,
            $dtoSchema,
            self::DEFAULT_DTO_SCHEMA,
        );

        return $this;
    }

    /**
     * @param DtoSchemaMap $schema
     */
    public function mergeDtoSchema(array $schema): void
    {
        $this->propertyMerger->mergeDtoSchema($schema);
    }

    /**
     * @param ?ConfigTypesMap $configSchema
     */
    public function setConfigSchema(?array $configSchema): self
    {
        $this->properties->configSchema = $this->setPropertyWithTracking(
            self::configSchema,
            $configSchema,
            self::DEFAULT_CONFIG_SCHEMA,
        );

        return $this;
    }

    public function setShouldValidateConfigSchemaOnBoot(?bool $enabled): self
    {
        $this->properties->shouldValidateConfigSchemaOnBoot = $this->setPropertyWithTracking(
            self::shouldValidateConfigSchemaOnBoot,
            $enabled,
            self::DEFAULT_VALIDATE_CONFIG_SCHEMA_ON_BOOT,
        );

        return $this;
    }

    /**
     * @param ConfigTypesMap $schema
     */
    public function mergeConfigSchema(array $schema): void
    {
        $this->propertyMerger->mergeConfigSchema($schema);
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->properties->eventDispatcher ??= SetupEventDispatcher::getDispatcher($this);
    }

    /**
     * @return ServicesToExtendMap
     */
    public function getServicesToExtend(): array
    {
        return $this->properties->servicesToExtend ?? self::DEFAULT_SERVICES_TO_EXTEND;
    }

    /**
     * @return ServiceFactoryMap
     */
    public function getFactories(): array
    {
        return $this->properties->factories ?? self::DEFAULT_FACTORIES;
    }

    /**
     * @return ServiceFactoryMap
     */
    public function getProtectedServices(): array
    {
        return $this->properties->protectedServices ?? self::DEFAULT_PROTECTED_SERVICES;
    }

    /**
     * @return ServiceAliasMap
     */
    public function getAliases(): array
    {
        return $this->properties->aliases ?? self::DEFAULT_ALIASES;
    }

    /**
     * @return ContextualBindingsMap
     */
    public function getContextualBindings(): array
    {
        return $this->properties->contextualBindings ?? self::DEFAULT_CONTEXTUAL_BINDINGS;
    }

    /**
     * @return HandlerRegistriesMap
     */
    public function getHandlerRegistries(): array
    {
        return $this->properties->handlerRegistries ?? self::DEFAULT_HANDLER_REGISTRIES;
    }

    /**
     * @return ProviderServicesToExtendMap
     */
    public function getProviderServicesToExtend(): array
    {
        return $this->properties->providerServicesToExtend ?? self::DEFAULT_PROVIDER_SERVICES_TO_EXTEND;
    }

    /**
     * @return PluginStacksMap
     */
    public function getPluginStacks(): array
    {
        return $this->properties->pluginStacks ?? self::DEFAULT_PLUGIN_STACKS;
    }

    /**
     * @return TagsMap
     */
    public function getTags(): array
    {
        return $this->properties->tags ?? self::DEFAULT_TAGS;
    }

    /**
     * @return AfterResolvingMap
     */
    public function getAfterResolvingCallbacks(): array
    {
        return $this->properties->afterResolvingCallbacks ?? self::DEFAULT_AFTER_RESOLVING_CALLBACKS;
    }

    /**
     * @return ServiceFactoryMap
     */
    public function getLazyServices(): array
    {
        return $this->properties->lazyServices ?? self::DEFAULT_LAZY_SERVICES;
    }

    /**
     * @return DefinitionSources
     */
    public function getDefinitions(): array
    {
        return $this->properties->definitions ?? self::DEFAULT_DEFINITIONS;
    }

    public function setFileCacheEnabled(?bool $flag): self
    {
        $this->properties->fileCacheEnabled = $this->setPropertyWithTracking(
            self::fileCacheEnabled,
            $flag,
            self::DEFAULT_FILE_CACHE_ENABLED,
        );

        return $this;
    }

    /**
     * Never set means the default, which is on. A `SetupGacela` built by hand
     * rather than from a `GacelaConfig` skips `SetupInitializer`, so the flag
     * stays null -- and reading that as "disabled" would silence the listeners
     * merged onto it from `gacela-{APP_ENV}.php`, the one arrangement in which
     * nothing sets it.
     */
    public function canCreateEventDispatcher(): bool
    {
        return $this->areEventListenersEnabled() && $this->hasEventListeners();
    }

    /**
     * Whether `disableEventListeners()` was not called. With it on and nothing
     * registered, the dispatcher still serves `#[AsListener]` methods.
     *
     * @internal
     */
    public function areEventListenersEnabled(): bool
    {
        return $this->properties->areEventListenersEnabled ?? self::DEFAULT_ARE_EVENT_LISTENERS_ENABLED;
    }

    /**
     * @param ?ConfigKeyValues $configKeyValues
     */
    public function setConfigKeyValues(?array $configKeyValues): self
    {
        $this->properties->configKeyValues = $this->setPropertyWithTracking(
            self::configKeyValues,
            $configKeyValues,
            self::DEFAULT_CONFIG_KEY_VALUES,
        );

        return $this;
    }

    /**
     * Grouped by event class, for the reports that count listeners per target.
     * The dispatcher reads {@see getSpecificListenerList()}, which keeps the
     * order across targets.
     *
     * @return SpecificListenersMap|null
     */
    public function getSpecificListeners(): ?array
    {
        if ($this->properties->specificListeners === null) {
            return null;
        }

        $grouped = [];
        foreach ($this->properties->specificListeners as [$event, $listener]) {
            $grouped[$event][] = $listener;
        }

        return $grouped;
    }

    /**
     * @internal Used by SetupEventDispatcher and PropertyMerger - do not call directly
     *
     * @return SpecificListenerList|null
     */
    public function getSpecificListenerList(): ?array
    {
        return $this->properties->specificListeners;
    }

    /**
     * @return list<callable>|null
     */
    public function getGenericListeners(): ?array
    {
        return $this->properties->genericListeners;
    }

    public function isPropertyChanged(string $name): bool
    {
        return $this->changeTracker->isChanged($name);
    }

    /**
     * Hand Gacela the dispatcher that *delivers* its events.
     *
     * It does not replace the listeners this setup registers: those say what
     * must run, this says where the events go, and both are requests the
     * application made. With any listener registered, the two are composed --
     * see {@see \Gacela\Framework\Event\Dispatcher\CompositeEventDispatcher}.
     *
     * A `Psr\EventDispatcher\EventDispatcherInterface` is accepted too and
     * wrapped in {@see \Gacela\Framework\Event\Dispatcher\PsrEventDispatcherAdapter},
     * so a host framework's own bus can be handed over as it is. Everything
     * downstream of this line sees one interface.
     *
     * Takes precedence over `disableEventListeners()`: that switch governs the
     * dispatcher Gacela would *build*, and this is one it does not build.
     */
    public function setEventDispatcher(EventDispatcherInterface|PsrEventDispatcherInterface $eventDispatcher): self
    {
        $eventDispatcher = PsrEventDispatcherAdapter::wrap($eventDispatcher);

        if ($eventDispatcher === $this->properties->eventDispatcher) {
            // Handing back the dispatcher Gacela derived for this very setup is
            // not a handover. Recording it would compose it with the listeners
            // it already owns, and every one of them would fire twice.
            return $this;
        }

        $this->properties->suppliedEventDispatcher = $eventDispatcher;
        $this->invalidateEventDispatcher();

        return $this;
    }

    /**
     * The dispatcher the application handed over, if it did.
     *
     * @internal Used by SetupMerger and by the diagnostics that report it
     */
    public function getSuppliedEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->properties->suppliedEventDispatcher;
    }

    /**
     * The transfer carries null when the application set none, and a null there
     * means "not configured" rather than "no dispatcher" -- writing it through
     * would replace one a `gacela.php` had already installed.
     */
    public function setEventDispatcherIfGiven(?EventDispatcherInterface $eventDispatcher): self
    {
        if ($eventDispatcher instanceof EventDispatcherInterface) {
            $this->setEventDispatcher($eventDispatcher);
        }

        return $this;
    }

    public function mergeFileCacheSettings(self $other): void
    {
        if ($other->isPropertyChanged(self::fileCacheEnabled)) {
            $this->setFileCacheEnabled($other->isFileCacheEnabled());
        }

        if ($other->isPropertyChanged(self::fileCacheDirectory)) {
            $this->setFileCacheDirectory($other->getFileCacheDirectory());
        }
    }

    public function merge(self $other): self
    {
        return (new SetupMerger($this))->merge($other);
    }

    /**
     * @param list<Closure> $servicesToExtend
     */
    public function addServicesToExtend(string $serviceId, array $servicesToExtend): self
    {
        $this->properties->servicesToExtend[$serviceId] ??= [];
        $this->properties->servicesToExtend[$serviceId] = [...$this->properties->servicesToExtend[$serviceId], ...$servicesToExtend];

        return $this;
    }

    /**
     * @param ExternalServicesMap $list
     */
    public function mergeExternalServices(array $list): void
    {
        $this->propertyMerger->mergeExternalServices($list);
    }

    /**
     * @param list<string> $list
     */
    public function mergeProjectNamespaces(array $list): void
    {
        $this->propertyMerger->mergeProjectNamespaces($list);
    }

    /**
     * @internal Used by SetupMerger - do not call directly
     *
     * @param list<string> $list
     */
    public function mergeDontDiscover(array $list): void
    {
        $this->propertyMerger->mergeDontDiscover($list);
    }

    /**
     * @internal Used by SetupMerger - do not call directly
     *
     * @param list<string> $list
     */
    public function mergeConfigDimensions(array $list): void
    {
        $this->propertyMerger->mergeConfigDimensions($list);
    }

    /**
     * @param ConfigKeyValues $list
     */
    public function mergeConfigKeyValues(array $list): void
    {
        $this->propertyMerger->mergeConfigKeyValues($list);
    }

    /**
     * @param list<class-string> $list
     */
    public function mergeGacelaConfigsToExtend(array $list): void
    {
        $this->propertyMerger->mergeGacelaConfigsToExtend($list);
    }

    /**
     * @param list<class-string|callable> $list
     */
    public function mergePlugins(array $list): void
    {
        $this->propertyMerger->mergePlugins($list);
    }

    /**
     * @param ServiceFactoryMap $list
     */
    public function mergeFactories(array $list): void
    {
        $this->propertyMerger->mergeFactories($list);
    }

    /**
     * @param ServiceFactoryMap $list
     */
    public function mergeProtectedServices(array $list): void
    {
        $this->propertyMerger->mergeProtectedServices($list);
    }

    /**
     * @param ServiceAliasMap $list
     */
    public function mergeAliases(array $list): void
    {
        $this->propertyMerger->mergeAliases($list);
    }

    /**
     * @param ContextualBindingsMap $list
     */
    public function mergeContextualBindings(array $list): void
    {
        $this->propertyMerger->mergeContextualBindings($list);
    }

    /**
     * @param ServiceFactoryMap $list
     */
    public function mergeLazyServices(array $list): void
    {
        $this->propertyMerger->mergeLazyServices($list);
    }

    /**
     * @return list<class-string>
     */
    public function getGacelaConfigsToExtend(): array
    {
        return $this->properties->gacelaConfigsToExtend ?? self::DEFAULT_GACELA_CONFIGS_TO_EXTEND;
    }

    /**
     * @return list<class-string|callable>
     */
    public function getPlugins(): array
    {
        return $this->properties->plugins ?? self::DEFAULT_PLUGINS;
    }

    /**
     * @internal Used by PropertyMerger - do not call directly
     *
     * @param ?list<class-string> $list
     */
    public function setGacelaConfigsToExtend(?array $list): self
    {
        $this->properties->gacelaConfigsToExtend = $this->setPropertyWithTracking(
            self::gacelaConfigsToExtend,
            $list,
            self::DEFAULT_GACELA_CONFIGS_TO_EXTEND,
        );

        return $this;
    }

    /**
     * @internal Used by PropertyMerger - do not call directly
     *
     * @param ?list<class-string|callable> $list
     */
    public function setPlugins(?array $list): self
    {
        $this->properties->plugins = $this->setPropertyWithTracking(
            self::plugins,
            $list,
            self::DEFAULT_PLUGINS,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     */
    public function setAreEventListenersEnabled(?bool $flag): self
    {
        $this->properties->areEventListenersEnabled = $this->setPropertyWithTracking(
            self::areEventListenersEnabled,
            $flag,
            self::DEFAULT_ARE_EVENT_LISTENERS_ENABLED,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?list<callable> $listeners
     */
    public function setGenericListeners(?array $listeners): self
    {
        $this->properties->genericListeners = $listeners ?? self::DEFAULT_GENERIC_LISTENERS;
        $this->invalidateEventDispatcher();

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ServicesToExtendMap $list
     */
    public function setServicesToExtend(?array $list): self
    {
        $this->properties->servicesToExtend = $this->setPropertyWithTracking(
            self::servicesToExtend,
            $list,
            self::DEFAULT_SERVICES_TO_EXTEND,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ServiceFactoryMap $list
     */
    public function setFactories(?array $list): self
    {
        $this->properties->factories = $this->setPropertyWithTracking(
            self::factories,
            $list,
            self::DEFAULT_FACTORIES,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ServiceFactoryMap $list
     */
    public function setProtectedServices(?array $list): self
    {
        $this->properties->protectedServices = $this->setPropertyWithTracking(
            self::protectedServices,
            $list,
            self::DEFAULT_PROTECTED_SERVICES,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ServiceAliasMap $list
     */
    public function setAliases(?array $list): self
    {
        $this->properties->aliases = $this->setPropertyWithTracking(
            self::aliases,
            $list,
            self::DEFAULT_ALIASES,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ContextualBindingsMap $list
     */
    public function setContextualBindings(?array $list): self
    {
        $this->properties->contextualBindings = $this->setPropertyWithTracking(
            self::contextualBindings,
            $list,
            self::DEFAULT_CONTEXTUAL_BINDINGS,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?HandlerRegistriesMap $list
     */
    public function setHandlerRegistries(?array $list): self
    {
        $this->properties->handlerRegistries = $this->setPropertyWithTracking(
            self::handlerRegistries,
            $list,
            self::DEFAULT_HANDLER_REGISTRIES,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ProviderServicesToExtendMap $list
     */
    public function setProviderServicesToExtend(?array $list): self
    {
        $this->properties->providerServicesToExtend = $this->setPropertyWithTracking(
            self::providerServicesToExtend,
            $list,
            self::DEFAULT_PROVIDER_SERVICES_TO_EXTEND,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?PluginStacksMap $list
     */
    public function setPluginStacks(?array $list): self
    {
        $this->properties->pluginStacks = $this->setPropertyWithTracking(
            self::pluginStacks,
            $list,
            self::DEFAULT_PLUGIN_STACKS,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?TagsMap $list
     */
    public function setTags(?array $list): self
    {
        $this->properties->tags = $this->setPropertyWithTracking(
            self::tags,
            $list,
            self::DEFAULT_TAGS,
        );

        return $this;
    }

    /**
     * @param TagsMap $list
     */
    public function mergeTags(array $list): void
    {
        $this->propertyMerger->mergeTags($list);
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?AfterResolvingMap $list
     */
    public function setAfterResolvingCallbacks(?array $list): self
    {
        $this->properties->afterResolvingCallbacks = $this->setPropertyWithTracking(
            self::afterResolvingCallbacks,
            $list,
            self::DEFAULT_AFTER_RESOLVING_CALLBACKS,
        );

        return $this;
    }

    /**
     * @param AfterResolvingMap $list
     */
    public function mergeAfterResolvingCallbacks(array $list): void
    {
        $this->propertyMerger->mergeAfterResolvingCallbacks($list);
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?ServiceFactoryMap $list
     */
    public function setLazyServices(?array $list): self
    {
        $this->properties->lazyServices = $this->setPropertyWithTracking(
            self::lazyServices,
            $list,
            self::DEFAULT_LAZY_SERVICES,
        );

        return $this;
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?DefinitionSources $list
     */
    public function setDefinitions(?array $list): self
    {
        $this->properties->definitions = $this->setPropertyWithTracking(
            self::definitions,
            $list,
            self::DEFAULT_DEFINITIONS,
        );

        return $this;
    }

    /**
     * @param DefinitionSources $list
     */
    public function mergeDefinitions(array $list): void
    {
        $this->propertyMerger->mergeDefinitions($list);
    }

    /**
     * @param HandlerRegistriesMap $list
     */
    public function mergeHandlerRegistries(array $list): void
    {
        $this->propertyMerger->mergeHandlerRegistries($list);
    }

    /**
     * @internal Used by SetupMerger - do not call directly
     *
     * @param PluginStacksMap $list
     */
    public function mergePluginStacks(array $list): void
    {
        $this->propertyMerger->mergePluginStacks($list);
    }

    /**
     * @internal Used by SetupMerger - do not call directly
     *
     * @param ProviderServicesToExtendMap $list
     */
    public function mergeProviderServicesToExtend(array $list): void
    {
        $this->propertyMerger->mergeProviderServicesToExtend($list);
    }

    /**
     * @internal Used by SetupInitializer - do not call directly
     *
     * @param ?SpecificListenerList $listeners
     */
    public function setSpecificListeners(?array $listeners): self
    {
        $this->properties->specificListeners = $listeners ?? self::DEFAULT_SPECIFIC_LISTENERS;
        $this->invalidateEventDispatcher();

        return $this;
    }

    /**
     * @internal Used by SetupMerger - do not call directly
     *
     * @param list<callable> $listeners
     */
    public function mergeGenericListeners(array $listeners): void
    {
        $this->propertyMerger->mergeGenericListeners($listeners);
    }

    /**
     * @internal Used by SetupMerger - do not call directly
     *
     * @param SpecificListenerList $listeners
     */
    public function mergeSpecificListeners(array $listeners): void
    {
        $this->propertyMerger->mergeSpecificListeners($listeners);
    }

    private function normalizedSourcePath(string $path): string
    {
        return preg_replace('#/+#', '/', str_replace('\\', '/', $path)) ?? $path;
    }

    /**
     * Throw away the dispatcher derived from this setup, so the next read
     * builds one from what the setup holds now.
     *
     * The provider memoizes whatever the resolver last returned and the
     * resolver reads this setup, so the memo one level up goes with it:
     * `Gacela::bootstrap()` dispatches its first event before `gacela.php` has
     * been merged in, and leaving that memo alone is how the merged listeners
     * used to never fire (#866).
     */
    private function invalidateEventDispatcher(): void
    {
        $this->properties->eventDispatcher = null;

        EventDispatcherProvider::refresh();
    }

    private function hasEventListeners(): bool
    {
        return ($this->properties->genericListeners !== null && $this->properties->genericListeners !== [])
            || ($this->properties->specificListeners !== null && $this->properties->specificListeners !== []);
    }

    /**
     * Helper method to set a property with change tracking and default value.
     *
     * @template T
     *
     * @param T $value
     * @param T $default
     *
     * @return T
     */
    private function setPropertyWithTracking(string $propertyName, mixed $value, mixed $default): mixed
    {
        $this->markPropertyAsChanged($propertyName, $value !== null);
        return $value ?? $default;
    }

    private function markPropertyAsChanged(string $name, bool $isChanged): void
    {
        if ($isChanged) {
            $this->changeTracker->markAsChanged($name);
        } else {
            $this->changeTracker->markAsUnchanged($name);
        }
    }
}
