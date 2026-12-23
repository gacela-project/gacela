<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\ServiceResolver\ChangedAccessor;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;

/**
 * @method CurrentMailer getMailer()
 */
#[ServiceMap(method: 'getMailer', className: CurrentMailer::class)]
final class MapsTheMailer
{
    use ServiceResolverAwareTrait;
}
