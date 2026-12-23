<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Returns;

use Gacela\Framework\AbstractFactory;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Pricing\PricingFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Tax\TaxRateInterface;

use function sprintf;

final class ReturnsFactory extends AbstractFactory
{
    public function describeRefund(string $article): string
    {
        return sprintf(
            'price:%d tax:%d note:%s reason:%s',
            $this->getProvidedDependency(PricingFacade::class)->priceOf($article),
            $this->getProvidedDependency(TaxRateInterface::class)->basisPoints(),
            $this->getProvidedDependency(ReturnsProvider::NOTE),
            $this->getProvidedDependency(ReturnsProvider::REASON) ?? 'none',
        );
    }
}
