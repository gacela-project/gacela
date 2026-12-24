<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\CrossModuleFixture\User;

use GacelaTest\Integration\Psalm\CrossModuleFixture\Shop\Domain\ShopOrder;

final class TouchesPropertiesOfTheOtherModule
{
    public int $own = 0;

    public function __construct(
        private readonly ShopOrder $order,
        private readonly ?ShopOrder $maybe,
    ) {
    }

    public function reads(): int
    {
        return $this->order->total;
    }

    public function readsNullsafe(): ?int
    {
        return $this->maybe?->total;
    }

    public function writes(): void
    {
        $this->order->total = 3;
    }

    public function adds(): void
    {
        $this->order->total += 3;
    }

    public function unpacks(): void
    {
        [$this->order->total, $this->own] = [3, 4];
    }

    public function usesItsOwn(): int
    {
        $this->own = 1;

        return $this->own;
    }
}
