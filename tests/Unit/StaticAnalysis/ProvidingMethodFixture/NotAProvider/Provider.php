<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\NotAProvider;

use DateTimeImmutable;
use Gacela\Framework\Attribute\Provides;

final class Provider
{
    #[Provides('CLOCK')]
    public function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
