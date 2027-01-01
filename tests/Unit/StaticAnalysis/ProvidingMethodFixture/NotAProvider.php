<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture;

use DateTimeImmutable;
use Gacela\Framework\Attribute\Provides;

final class NotAProvider
{
    #[Provides('CLOCK')]
    public function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
