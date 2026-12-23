<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\UserCalls;

use GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService;

trait ReachesIntoTheShop
{
    public function reach(ShopService $shop): string
    {
        return $shop->run();
    }
}
