<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain;

/**
 * Owned by Shop, so a call on a Shop service stays inside the module. `$this`
 * is a class of another module, and calling it, or what it holds, is no
 * crossing either.
 */
trait RunsTheShop
{
    public function runTheShop(ShopService $shop): string
    {
        return $shop->run() . $this->suffix() . $this->ownHelper->help();
    }

    private function suffix(): string
    {
        return '!';
    }
}
