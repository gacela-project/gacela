<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\CrossModuleFixture\User;

use GacelaTest\Integration\Psalm\CrossModuleFixture\Shop\Domain\ShopService;

/**
 * Two classes use it, and the crossing is written once.
 */
trait NamesTheOtherModuleInATrait
{
    public function build(): ShopService
    {
        return new ShopService();
    }
}
