<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Returns;

use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;
use Gacela\Framework\Container\Container;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Pricing\PricingFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Tax\StandardTaxRate;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Tax\TaxRateInterface;

/**
 * Builds its dependencies itself and registers them under their class name,
 * the way the guide for coding agents shows it.
 */
final class ReturnsProvider extends AbstractProvider
{
    public const NOTE = 'RETURNS_NOTE';

    /** Optional, and a number to PHP when it is an array key. */
    public const REASON = '404';

    #[Provides(PricingFacade::class)]
    public function pricingFacade(): PricingFacade
    {
        return new PricingFacade();
    }

    public function provideModuleDependencies(Container $container): void
    {
        $container->set(TaxRateInterface::class, static fn (): TaxRateInterface => new StandardTaxRate());
        $container->set(self::NOTE, 'from the provider');
        $container->set(self::REASON, null);
    }
}
