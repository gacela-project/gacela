<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\UserCalls;

use GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService;

final class UnionCallFactory
{
    public function orFalse(ShopService|false $shop): string
    {
        return $shop->run();
    }

    public function orString(ShopService|string $shop): string
    {
        return $shop->run();
    }

    public function anyObject(object $shop): string
    {
        return $shop->run();
    }
}
