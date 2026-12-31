<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\ServiceResolver\Module;

use Gacela\Framework\ServiceResolverAwareTrait;

/**
 * A docblock that names no Config.
 */
final class FakeUndeclaredConfigCommand
{
    use ServiceResolverAwareTrait;
}
