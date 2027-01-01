<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\ServiceMapUnusedFixture;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;

#[ServiceMap(method: 'getFacade', className: FixtureFacade::class)]
final class NeverCalls
{
    use ServiceResolverAwareTrait;
}
