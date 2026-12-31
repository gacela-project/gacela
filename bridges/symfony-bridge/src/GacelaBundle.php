<?php

declare(strict_types=1);

namespace Gacela\SymfonyBridge;

use Gacela\SymfonyBridge\DependencyInjection\GacelaExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Gacela inside a Symfony application. It bootstraps Gacela from the kernel, and
 * registers the `#[Inject]` compiler pass, the console commands, and a cache
 * warmer for Symfony's own `cache:warmup`.
 *
 * ```php
 * // config/bundles.php
 * return [
 *     Gacela\SymfonyBridge\GacelaBundle::class => ['all' => true],
 * ];
 * ```
 */
final class GacelaBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new GacelaInjectCompilerPass(GacelaExtension::CONTAINER_ID, onlyWhenRegistered: true));
    }

    /**
     * Every boot bootstraps again, so the latest kernel's configuration applies.
     */
    public function boot(): void
    {
        $container = $this->container;
        if (!$container instanceof \Symfony\Component\DependencyInjection\ContainerInterface || !$container->has(GacelaExtension::BOOTSTRAPPER_ID)) {
            return;
        }

        $bootstrapper = $container->get(GacelaExtension::BOOTSTRAPPER_ID);
        if ($bootstrapper instanceof GacelaBootstrapper) {
            $bootstrapper->bootstrap();
        }

        // Built here so the services resetter reaches it: it resets only the
        // services a request has already built, and nothing else builds this one.
        $container->get(GacelaExtension::REQUEST_STATE_RESETTER_ID);
    }
}
