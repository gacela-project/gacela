<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Returns;

use Gacela\Framework\AbstractFacade;

/**
 * @extends AbstractFacade<ReturnsFactory>
 */
final class ReturnsFacade extends AbstractFacade
{
    public function refund(string $article): string
    {
        return $this->getFactory()->describeRefund($article);
    }
}
