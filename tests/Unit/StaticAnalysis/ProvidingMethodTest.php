<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis;

use Gacela\StaticAnalysis\ProvidingMethod;
use GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\BrokenProvider;
use GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\ModuleProvider;
use GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\NotAProvider;
use PHPUnit\Framework\TestCase;

final class ProvidingMethodTest extends TestCase
{
    private const FACTORY = __NAMESPACE__ . '\ProvidingMethodFixture\ModuleFactory';

    public function test_it_names_the_method_that_provides_the_id(): void
    {
        self::assertSame('clock', ProvidingMethod::nameFor(self::FACTORY, ModuleProvider::class, 'CLOCK'));
    }

    public function test_the_last_method_wins_as_in_the_container(): void
    {
        self::assertSame('second', ProvidingMethod::nameFor(self::FACTORY, ModuleProvider::class, 'TWICE'));
    }

    public function test_an_id_that_no_method_provides(): void
    {
        self::assertNull(ProvidingMethod::nameFor(self::FACTORY, ModuleProvider::class, 'UNKNOWN'));
    }

    public function test_the_provider_of_another_module(): void
    {
        self::assertNull(ProvidingMethod::nameFor('App\Other\OtherFactory', ModuleProvider::class, 'CLOCK'));
    }

    public function test_a_class_that_is_not_a_provider(): void
    {
        self::assertNull(ProvidingMethod::nameFor(self::FACTORY, NotAProvider::class, 'CLOCK'));
    }

    public function test_a_provider_that_cannot_be_loaded(): void
    {
        self::assertNull(ProvidingMethod::nameFor('App\Gone\Factory', 'App\Gone\Provider', 'CLOCK'));
        self::assertNull(ProvidingMethod::nameFor('Factory', 'MissingGlobalProvider', 'CLOCK'));
    }

    public function test_an_attribute_that_cannot_be_read(): void
    {
        self::assertNull(ProvidingMethod::nameFor(self::FACTORY, BrokenProvider::class, 'CLOCK'));
    }
}
