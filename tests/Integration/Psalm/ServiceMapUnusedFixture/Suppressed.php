<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\ServiceMapUnusedFixture;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;

/**
 * @psalm-suppress GacelaServiceMapUnused
 */
#[ServiceMap(method: 'getFacade', className: FixtureFacade::class)]
final class Suppressed
{
    use ServiceResolverAwareTrait;
}
