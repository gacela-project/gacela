<?php

declare(strict_types=1);

namespace Gacela\LaravelBridge;

use Gacela\Framework\Bootstrap\IntegrationBootstrapper;
use Psr\Container\ContainerInterface;

/**
 * Bootstraps Gacela from the Laravel application: passes its container to
 * {@see IntegrationBootstrapper} as a lookup.
 *
 * Each boot runs it again, and the latest configuration applies. Package tests
 * build a fresh application every time.
 *
 * @psalm-import-type BootstrapOptions from IntegrationBootstrapper
 */
final class GacelaBootstrapper
{
    private readonly IntegrationBootstrapper $inner;

    /**
     * @param BootstrapOptions $options
     * @param array<string, string> $externalServices gacela key => laravel binding id
     */
    public function __construct(
        string $appRootDir,
        array $options,
        ContainerInterface $services,
        array $externalServices = [],
    ) {
        $this->inner = new IntegrationBootstrapper(
            $appRootDir,
            $options,
            static function (string $serviceId) use ($services): object {
                /** @var object $service */
                $service = $services->get($serviceId);

                return $service;
            },
            $externalServices,
        );
    }

    public function bootstrap(): void
    {
        $this->inner->bootstrap();
    }
}
