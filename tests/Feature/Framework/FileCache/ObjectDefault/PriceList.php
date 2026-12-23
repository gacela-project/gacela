<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Framework\FileCache\ObjectDefault;

final class PriceList
{
    public function __construct(
        public readonly Money $minimum = new Money(5),
    ) {
    }
}
