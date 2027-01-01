<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\Fixture;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFactory;

/**
 * @extends AbstractFactory<AbstractConfig>
 */
final class ProviderConstantFactory extends AbstractFactory
{
    public function valid(): int
    {
        return $this->getProvidedDependency(FixtureProvider::CLOCK)->now();
    }

    public function typo(): void
    {
        $this->getProvidedDependency(FixtureProvider::CLOCK)->typoOnTheClock();
    }
}
