<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\UserCalls;

use GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared\RunsAnyShop;

final class SharedTraitFactory
{
    use RunsAnyShop;
}
