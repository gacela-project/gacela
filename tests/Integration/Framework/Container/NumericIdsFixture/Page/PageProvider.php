<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container\NumericIdsFixture\Page;

use ArrayObject;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;
use Gacela\Framework\Container\Container;

final class PageProvider extends AbstractProvider
{
    public function provideModuleDependencies(Container $container): void
    {
        $container->set('500', static fn (): ArrayObject => new ArrayObject(['set']));
    }

    /**
     * @return ArrayObject<int, string>
     */
    #[Provides('501')]
    public function provided(): ArrayObject
    {
        return new ArrayObject(['provided']);
    }
}
