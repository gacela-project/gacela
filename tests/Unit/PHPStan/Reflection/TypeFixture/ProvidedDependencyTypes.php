<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Reflection\TypeFixture;

use Gacela\Framework\AbstractFactory;
use GacelaTest\Unit\PHPStan\Reflection\Fixture\MappedFacade;
use GacelaTest\Unit\PHPStan\Reflection\TypeFixture\OtherModule\OtherModuleProvider;

use function PHPStan\Testing\assertType;

/**
 * Type assertions for GetProvidedDependencyReturnTypeExtension, checked by
 * GetProvidedDependencyTypeInferenceTest. PSR-4 compliant on purpose: PHPStan
 * has to reflect this class to know `$this` is an AbstractFactory, or the
 * extension never fires and every assertion trivially reads `mixed`.
 */
final class ProvidedDependencyTypes extends AbstractFactory
{
    public function classStringKeyIsTyped(): void
    {
        assertType(MappedFacade::class, $this->getProvidedDependency(MappedFacade::class));
    }

    public function interfaceKeyIsTyped(): void
    {
        assertType(SomeContract::class, $this->getProvidedDependency(SomeContract::class));
    }

    public function eitherOfTwoClassKeysIsTheUnion(bool $flag): void
    {
        assertType(MappedFacade::class . '|' . SomeContract::class, $this->getProvidedDependency($flag ? MappedFacade::class : SomeContract::class));
    }

    public function aClassKeyOrAStringKeyStaysMixed(bool $flag): void
    {
        assertType('mixed', $this->getProvidedDependency($flag ? MappedFacade::class : 'some.service'));
    }

    public function stringKeyStaysMixed(): void
    {
        assertType('mixed', $this->getProvidedDependency('some.service'));
    }

    public function unknownClassStringStaysMixed(): void
    {
        assertType('mixed', $this->getProvidedDependency('Not\A\Real\Class'));
    }

    public function nonConstantKeyStaysMixed(string $key): void
    {
        assertType('mixed', $this->getProvidedDependency($key));
    }

    public function aConstantOfTheProviderIsWhatItsMethodReturns(): void
    {
        assertType(MappedFacade::class, $this->getProvidedDependency(TypeFixtureProvider::MAPPED_FACADE));
    }

    public function theDocblockOfTheProvidingMethodCounts(): void
    {
        assertType('list<' . SomeContract::class . '>', $this->getProvidedDependency(TypeFixtureProvider::CONTRACTS));
    }

    public function aNullableServiceStaysNullable(): void
    {
        assertType(SomeContract::class . '|null', $this->getProvidedDependency(TypeFixtureProvider::MAYBE));
    }

    public function aConstantThatNoMethodProvidesStaysMixed(): void
    {
        assertType('mixed', $this->getProvidedDependency(TypeFixtureProvider::NOT_PROVIDED));
    }

    public function aConstantOfAnotherModuleStaysMixed(): void
    {
        assertType('mixed', $this->getProvidedDependency(OtherModuleProvider::MAPPED_FACADE));
    }

    public function theSameIdWrittenAsAStringStaysMixed(): void
    {
        assertType('mixed', $this->getProvidedDependency('MAPPED_FACADE'));
    }
}
