<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

use Attribute;

/**
 * Marks a provider method as a container service factory.
 *
 * The return value is registered under `$id`, and the method only runs when the
 * service is resolved. A `Container` or `ContainerInterface` parameter receives
 * the container.
 *
 * ```php
 * use Gacela\Framework\AbstractProvider;
 * use Gacela\Framework\Attribute\Provides;
 * use Gacela\Framework\Container\Container;
 *
 * final class MyProvider extends AbstractProvider
 * {
 *     #[Provides('COMMANDS')]
 *     public function commands(): array
 *     {
 *         return [new MyCommand()];
 *     }
 *
 *     #[Provides('EXTERNAL_FACADE')]
 *     public function externalFacade(Container $container): OtherFacade
 *     {
 *         return $container->getLocator()->getRequired(OtherFacade::class);
 *     }
 * }
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Provides
{
    public function __construct(
        public readonly string $id,
    ) {
    }
}
