<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container\NumericIdsFixture\Page;

use ArrayObject;
use Gacela\Framework\AbstractFacade;

/**
 * @extends AbstractFacade<PageFactory>
 */
final class PageFacade extends AbstractFacade
{
    /**
     * @return ArrayObject<int, string>
     */
    public function page(string $id): ArrayObject
    {
        return $this->getFactory()->page($id);
    }
}
