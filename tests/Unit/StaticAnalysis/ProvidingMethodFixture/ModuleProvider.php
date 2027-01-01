<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture;

use DateTimeImmutable;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

final class ModuleProvider extends AbstractProvider
{
    #[Provides('CLOCK')]
    public function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }

    #[Provides('TWICE')]
    public function first(): string
    {
        return 'first';
    }

    #[Provides('TWICE')]
    public function second(): string
    {
        return 'second';
    }
}
