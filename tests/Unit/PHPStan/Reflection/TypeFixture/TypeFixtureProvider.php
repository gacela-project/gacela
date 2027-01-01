<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Reflection\TypeFixture;

use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;
use GacelaTest\Unit\PHPStan\Reflection\Fixture\MappedFacade;

final class TypeFixtureProvider extends AbstractProvider
{
    public const MAPPED_FACADE = 'MAPPED_FACADE';

    public const CONTRACTS = 'CONTRACTS';

    public const MAYBE = 'MAYBE';

    public const NOT_PROVIDED = 'NOT_PROVIDED';

    #[Provides(self::MAPPED_FACADE)]
    public function mappedFacade(): MappedFacade
    {
        return new MappedFacade();
    }

    /**
     * @return list<SomeContract>
     */
    #[Provides(self::CONTRACTS)]
    public function contracts(): array
    {
        return [];
    }

    #[Provides(self::MAYBE)]
    public function maybe(): ?SomeContract
    {
        return null;
    }
}
