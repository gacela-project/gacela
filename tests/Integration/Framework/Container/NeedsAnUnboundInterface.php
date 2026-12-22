<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use GacelaTest\Fixtures\StringValueInterface;

final class NeedsAnUnboundInterface
{
    public function __construct(
        public readonly StringValueInterface $value,
    ) {
    }
}
