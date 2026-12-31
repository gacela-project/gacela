<?php

declare(strict_types=1);

namespace Gacela\SymfonyBridge;

use Gacela\Framework\Bootstrap\IntegrationBootstrapper;
use Psr\Container\ContainerInterface;

/**
 * Bootstraps Gacela from the Symfony kernel: passes its container to
 * {@see IntegrationBootstrapper} as a lookup.
 *
 * Each boot runs it again, and the latest configuration applies. Functional tests
 * boot a kernel several times in one process.
 *
 * @psalm-import-type BootstrapOptions from IntegrationBootstrapper
 */
final class GacelaBootstrapper
{
    private readonly IntegrationBootstrapper $inner;

    /**
     * @param BootstrapOptions $options
     * @param array<string, string> $externalServices gacela key => symfony service id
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
