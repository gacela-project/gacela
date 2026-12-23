<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\CrossModuleFixture\User;

use GacelaTest\Integration\Psalm\CrossModuleFixture\Shop\Domain\ShopService;

/**
 * @psalm-suppress GacelaCrossModuleAccess
 */
trait SuppressedTrait
{
    public function build(): ShopService
    {
        return new ShopService();
    }
}
