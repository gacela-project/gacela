<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\Attribute\Providers;

use LogicException;

final class InvokableService
{
    public function __invoke(): never
    {
        throw new LogicException('The container must not call a service.');
    }
}
