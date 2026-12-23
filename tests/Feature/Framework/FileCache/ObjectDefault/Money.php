<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Framework\FileCache\ObjectDefault;

final class Money
{
    public function __construct(
        public readonly int $amount,
    ) {
    }
}
