<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared;

use GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService;

trait RunsAnyShop
{
    public function runAny(ShopService $shop): string
    {
        return $shop->run();
    }
}
