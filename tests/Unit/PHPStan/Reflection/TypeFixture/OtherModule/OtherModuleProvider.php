<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Reflection\TypeFixture\OtherModule;

use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;
use GacelaTest\Unit\PHPStan\Reflection\Fixture\MappedFacade;

final class OtherModuleProvider extends AbstractProvider
{
    public const MAPPED_FACADE = 'MAPPED_FACADE';

    #[Provides(self::MAPPED_FACADE)]
    public function mappedFacade(): MappedFacade
    {
        return new MappedFacade();
    }
}
