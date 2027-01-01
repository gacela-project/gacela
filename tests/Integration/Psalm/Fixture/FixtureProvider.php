<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\Fixture;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

/**
 * @extends AbstractProvider<AbstractConfig>
 */
final class FixtureProvider extends AbstractProvider
{
    public const CLOCK = 'CLOCK';

    #[Provides(self::CLOCK)]
    public function clock(): ProvidedClock
    {
        return new ProvidedClock();
    }
}
