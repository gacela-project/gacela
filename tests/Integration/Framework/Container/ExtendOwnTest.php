<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use ArrayObject;
use Closure;
use Gacela\Framework\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scope is a module, its parent the application, and both have the id. The
 * extension names the Provider of the module, however that registers it.
 */
final class ExtendOwnTest extends TestCase
{
    #[DataProvider('registrations')]
    public function test_a_scope_extends_what_it_registers_itself(Closure $register, mixed $expected): void
    {
        $parent = new Container();
        $parent->set('id', static fn (): array => ['the application']);

        $scope = $parent->createScope();
        $scope->extendOwn('id', static fn (array $current): array => [...$current, 'extended']);

        $register($scope);

        self::assertEquals($expected, $scope->get('id'));
        self::assertSame(['the application'], $parent->get('id'));
    }

    /**
     * @return iterable<string, array{Closure(Container): mixed, mixed}>
     */
    public static function registrations(): iterable
    {
        yield 'a service' => [static fn (Container $scope) => $scope->set('id', static fn (): array => ['a service']), ['a service', 'extended']];
        yield 'a value' => [static fn (Container $scope) => $scope->set('id', ['a value']), ['a value', 'extended']];
        yield 'a definition' => [static fn (Container $scope): array => $scope->load(['id' => ['value' => ['a definition']]]), ['a definition', 'extended']];
        yield 'a definition file' => [static fn (Container $scope): array => $scope->loadFile(__DIR__ . '/ExtendOwnFixture/definitions.php'), ['a file', 'extended']];
        yield 'the last of two' => [
            static function (Container $scope): void {
                $scope->set('id', ['first']);
                $scope->set('id', ['second']);
            },
            ['second', 'extended'],
        ];
        yield 'a class to build, which stores nothing' => [static fn (Container $scope): array => $scope->load(['id' => ArrayObject::class]), new ArrayObject()];
        yield 'null, which counts as nothing' => [static fn (Container $scope) => $scope->set('id', null), ['the application']];
        yield 'nothing' => [static fn (): null => null, ['the application']];
    }

    public function test_an_extension_that_the_container_refuses_says_so(): void
    {
        $parent = new Container();
        $parent->set('id', static fn (): array => ['the application']);

        $scope = $parent->createScope();
        $scope->extendOwn('id', static fn (mixed $current): mixed => $current);

        $this->expectExceptionMessage('protected');

        $scope->set('id', $scope->protect(static fn (): string => 'a callback'));
    }
}
