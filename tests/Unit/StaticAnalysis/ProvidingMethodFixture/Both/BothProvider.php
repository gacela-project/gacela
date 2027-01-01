<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\Both;

use DateTimeImmutable;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

final class BothProvider extends AbstractProvider
{
    #[Provides('CLOCK')]
    public function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
