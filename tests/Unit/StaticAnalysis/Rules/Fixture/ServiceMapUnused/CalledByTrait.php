<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;

#[ServiceMap(method: 'getFacade', className: WalletFacade::class)]
final class CalledByTrait
{
    use CallingTrait;
    use ServiceResolverAwareTrait;
}
