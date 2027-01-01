<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis;

use Gacela\StaticAnalysis\ProvidingMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProvidingMethodTest extends TestCase
{
    private const FIXTURE = __NAMESPACE__ . '\ProvidingMethodFixture';

    public function test_it_names_the_method_that_provides_the_id(): void
    {
        self::assertSame('clock', $this->nameIn('Plain', 'Provider', 'CLOCK'));
    }

    public function test_the_last_method_wins_as_in_the_container(): void
    {
        self::assertSame('second', $this->nameIn('Plain', 'Provider', 'TWICE'));
    }

    public function test_an_id_that_no_method_provides(): void
    {
        self::assertNull($this->nameIn('Plain', 'Provider', 'UNKNOWN'));
    }

    /**
     * The same order as the finder rules: with the module name first.
     */
    public function test_only_the_provider_that_the_factory_runs_counts(): void
    {
        self::assertSame('clock', $this->nameIn('Both', 'BothProvider', 'CLOCK'));
        self::assertNull($this->nameIn('Both', 'Provider', 'CLOCK'));
        self::assertNull($this->nameIn('Both', 'AuxProvider', 'CLOCK'));
    }

    public function test_the_provider_of_another_module(): void
    {
        self::assertNull(ProvidingMethod::nameFor('App\Other\OtherFactory', self::FIXTURE . '\Plain\Provider', 'CLOCK'));
    }

    #[DataProvider('idsWithoutAReliableType')]
    public function test_a_method_that_may_not_return_what_it_declares(string $id): void
    {
        self::assertNull($this->nameIn('Plain', 'Provider', $id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsWithoutAReliableType(): iterable
    {
        yield 'the container invokes it on the second read' => ['INVOKABLE'];
        yield 'a closure' => ['CLOSURE'];
        yield 'an invokable in a union' => ['UNION'];
        yield 'void' => ['VOID'];
        yield 'a template' => ['TEMPLATE'];
    }

    public function test_a_class_that_is_not_a_provider(): void
    {
        self::assertNull($this->nameIn('NotAProvider', 'Provider', 'CLOCK'));
    }

    public function test_a_provider_that_cannot_be_loaded(): void
    {
        self::assertNull(ProvidingMethod::nameFor('App\Gone\Factory', 'App\Gone\Provider', 'CLOCK'));
        self::assertNull(ProvidingMethod::nameFor('Factory', 'Provider', 'CLOCK'));
    }

    public function test_an_attribute_that_cannot_be_read(): void
    {
        self::assertNull($this->nameIn('Broken', 'Provider', 'CLOCK'));
    }

    private function nameIn(string $module, string $provider, string $id): ?string
    {
        $namespace = self::FIXTURE . '\\' . $module . '\\';

        return ProvidingMethod::nameFor($namespace . 'Factory', $namespace . $provider, $id);
    }
}
