<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\UserCalls;

use GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\RunsTheShop;

final class TraitCallFactory
{
    use ReachesIntoTheShop;
    use RunsTheShop;

    public function __construct(
        private readonly OwnHelper $ownHelper,
    ) {
    }
}
