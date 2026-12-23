<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\ServiceResolver\ChangedAccessor;

use Gacela\Framework\ServiceResolverAwareTrait;

/**
 * @method CurrentMailer getMailer()
 */
final class DocumentsTheMailer
{
    use ServiceResolverAwareTrait;
}
