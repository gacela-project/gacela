<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\Plain;

final class Invokable
{
    public function __invoke(): string
    {
        return 'invoked';
    }
}
