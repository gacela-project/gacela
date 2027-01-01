<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture;

use DateTimeImmutable;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

final class BrokenProvider extends AbstractProvider
{
    #[Provides(MissingIds::CLOCK)]
    public function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
