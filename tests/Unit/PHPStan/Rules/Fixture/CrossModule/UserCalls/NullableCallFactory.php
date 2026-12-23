<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\UserCalls;

use Closure;
use GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService;

/**
 * An optional dependency, called without a null check, and handed on as a
 * callable. Both cross the boundary like a plain call.
 */
final class NullableCallFactory
{
    public function __construct(
        private readonly ?ShopService $shop,
    ) {
    }

    public function build(): string
    {
        return $this->shop->run();
    }

    public function later(ShopService $shop): Closure
    {
        return $shop->run(...);
    }
}
