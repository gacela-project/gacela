<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap;

use Gacela\Framework\Config\Schema\ConfigType;
use Gacela\Framework\Dto\Schema\DtoType;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;

/**
 * Main configuration interface for Gacela framework setup.
 *
 * @psalm-type ConfigKeyValues = array<array-key, mixed>
 * @psalm-type ConfigTypesMap = array<array-key, ConfigType>
 * @psalm-type DtoSchemaMap = array<string, array<string, DtoType>>
 */
interface SetupGacelaInterface extends BuilderConfigurationInterface, ContainerConfigurationInterface, CacheConfigurationInterface
{
    /**
     * Get the list of project namespaces.
     *
     * @return list<string>
     */
    public function getProjectNamespaces(): array;

    /**
     * Environment variables that select configuration beyond APP_ENV, in
     * declaration order.
     *
     * @return list<string>
     */
    public function getConfigDimensions(): array;

    /**
     * Get the list of paths scanned when discovering application modules.
     * Empty array means scan the application root directory.
     *
     * @return list<string>
     */
    public function getAppModulePaths(): array;

    /**
     * Get the list of key:value configuration.
     *
     * @return ConfigKeyValues
     */
    public function getConfigKeyValues(): array;

    /**
     * What the application's configuration is declared to contain.
     *
     * @return ConfigTypesMap
     */
    public function getConfigSchema(): array;

    /**
     * The data shapes the application declares, by the class each generates.
     *
     * @return DtoSchemaMap
     */
    public function getDtoSchema(): array;

    public function shouldValidateConfigSchemaOnBoot(): bool;

    public function getStubsDir(): string;

    public function getEventDispatcher(): EventDispatcherInterface;

    public function merge(SetupGacela $other): self;

    /**
     * @return list<class-string>
     */
    public function getGacelaConfigsToExtend(): array;

    /**
     * @return list<class-string|callable>
     */
    public function getPlugins(): array;
}
