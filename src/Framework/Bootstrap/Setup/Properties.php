<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap\Setup;

use Gacela\Framework\Bootstrap\BuilderConfigurationInterface;
use Gacela\Framework\Bootstrap\ContainerConfigurationInterface;
use Gacela\Framework\Bootstrap\SetupGacelaInterface;
use Gacela\Framework\Config\GacelaConfigBuilder\AppConfigBuilder;
use Gacela\Framework\Config\GacelaConfigBuilder\BindingsBuilder;
use Gacela\Framework\Config\GacelaConfigBuilder\SuffixTypesBuilder;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Config\Schema\ConfigType;
use Gacela\Framework\Dto\Schema\DtoType;
use Gacela\Framework\Event\Dispatcher\ConfigurableEventDispatcher;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;

/**
 * Value object that holds all SetupGacela properties.
 *
 * @psalm-import-type BindingsMap from GacelaConfigFileInterface
 * @psalm-import-type ExternalServicesMap from BuilderConfigurationInterface
 * @psalm-import-type ServiceFactoryMap from ContainerConfigurationInterface
 * @psalm-import-type ServiceAliasMap from ContainerConfigurationInterface
 * @psalm-import-type ServicesToExtendMap from ContainerConfigurationInterface
 * @psalm-import-type HandlerRegistriesMap from ContainerConfigurationInterface
 * @psalm-import-type PluginStacksMap from ContainerConfigurationInterface
 * @psalm-import-type ProviderServicesToExtendMap from ContainerConfigurationInterface
 * @psalm-import-type TagsMap from ContainerConfigurationInterface
 * @psalm-import-type AfterResolvingMap from ContainerConfigurationInterface
 * @psalm-import-type DefinitionSources from ContainerConfigurationInterface
 * @psalm-import-type ContextualBindingsMap from ContainerConfigurationInterface
 * @psalm-import-type ConfigKeyValues from SetupGacelaInterface
 * @psalm-import-type SpecificListenerList from ConfigurableEventDispatcher
 * @psalm-import-type ConfigTypesMap from SetupGacelaInterface
 * @psalm-import-type DtoSchemaMap from SetupGacelaInterface
 */
final class Properties
{
    /** @var callable(AppConfigBuilder):void */
    public $appConfigFn;

    /** @var callable(BindingsBuilder,array<string,mixed>):void */
    public $bindingsFn;

    /** @var callable(SuffixTypesBuilder):void */
    public $suffixTypesFn;

    /** @var ?ExternalServicesMap */
    public ?array $externalServices = null;

    public ?AppConfigBuilder $appConfigBuilder = null;

    public ?SuffixTypesBuilder $suffixTypesBuilder = null;

    public ?BindingsBuilder $bindingsBuilder = null;

    public ?bool $shouldResetInMemoryCache = null;

    public ?bool $fileCacheEnabled = null;

    public ?string $fileCacheDirectory = null;

    /** @var ?list<string> */
    public ?array $projectNamespaces = null;

    /** @var ?list<string> */
    public ?array $configDimensions = null;

    /** @var ?list<string> */
    public ?array $appModulePaths = null;

    /** @var ?list<string> */
    public ?array $dontDiscover = null;

    /** @var ?ConfigKeyValues */
    public ?array $configKeyValues = null;

    /** @var ?ConfigTypesMap */
    public ?array $configSchema = null;

    /** @var ?DtoSchemaMap */
    public ?array $dtoSchema = null;

    public ?bool $shouldValidateConfigSchemaOnBoot = null;

    public ?string $stubsDir = null;

    public ?bool $areEventListenersEnabled = null;

    /** @var ?list<callable> */
    public ?array $genericListeners = null;

    /** @var ?SpecificListenerList */
    public ?array $specificListeners = null;

    /**
     * What was last *derived* from this setup -- a memo, thrown away whenever
     * the listeners change.
     */
    public ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * What the application handed over through `setEventDispatcher()`.
     *
     * Kept apart from the memo above. Storing the handover in that one slot is
     * how it used to be lost -- a merge bringing listeners overwrote it -- and,
     * now that the dispatcher is rebuilt from the setup, is how the listeners
     * would come back composed with themselves and fire twice.
     */
    public ?EventDispatcherInterface $suppliedEventDispatcher = null;

    /** @var ?ServicesToExtendMap */
    public ?array $servicesToExtend = null;

    /** @var ?ProviderServicesToExtendMap */
    public ?array $providerServicesToExtend = null;

    /** @var ?ServiceFactoryMap */
    public ?array $factories = null;

    /** @var ?ServiceFactoryMap */
    public ?array $protectedServices = null;

    /** @var ?ServiceAliasMap */
    public ?array $aliases = null;

    /** @var ?ContextualBindingsMap */
    public ?array $contextualBindings = null;

    /** @var ?ServiceFactoryMap */
    public ?array $lazyServices = null;

    /** @var ?list<class-string> */
    public ?array $gacelaConfigsToExtend = null;

    /** @var ?list<class-string|callable> */
    public ?array $plugins = null;

    /** @var ?HandlerRegistriesMap */
    public ?array $handlerRegistries = null;

    /** @var ?PluginStacksMap */
    public ?array $pluginStacks = null;

    /** @var ?TagsMap */
    public ?array $tags = null;

    /** @var ?AfterResolvingMap */
    public ?array $afterResolvingCallbacks = null;

    /** @var ?DefinitionSources */
    public ?array $definitions = null;

    public function __construct()
    {
        $emptyFn = static function (): void {};

        $this->appConfigFn = $emptyFn;
        $this->bindingsFn = $emptyFn;
        $this->suffixTypesFn = $emptyFn;
    }
}
