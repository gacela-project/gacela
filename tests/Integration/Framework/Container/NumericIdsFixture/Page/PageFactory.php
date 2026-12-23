<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container\NumericIdsFixture\Page;

use ArrayObject;
use Gacela\Framework\AbstractFactory;

final class PageFactory extends AbstractFactory
{
    /**
     * @return ArrayObject<int, string>
     */
    public function page(string $id): ArrayObject
    {
        return $this->getProvidedDependency($id);
    }
}
