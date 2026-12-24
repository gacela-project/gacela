<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use ArrayObject;
use Closure;
use Gacela\Framework\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        yield 'a service that a definition tags' => [
            static function (Container $scope): void {
                $scope->set('id', ['a service']);
                $scope->load(['id' => ['tags' => ['tagged']]]);
            },
            ['a service', 'extended'],
        ];
        yield 'a service that is read before a definition tags it' => [
            static function (Container $scope): void {
                $scope->set('id', ['a service']);
                $scope->get('id');
                $scope->load(['id' => ['tags' => ['tagged']]]);
            },
            ['a service', 'extended'],
        ];
        yield 'a definition that is read at once' => [
            static fn (Container $scope): array => $scope->load(['id' => ['value' => ['a definition']]], $scope->get(...)),
            ['a definition', 'extended'],
        ];
        yield 'a service after a definition that tags it' => [
            static function (Container $scope): void {
                $scope->load(['id' => ['tags' => ['tagged']]]);
                $scope->set('id', ['a service']);
            },
            ['a service', 'extended'],
        ];
        yield 'a class to build, which stores nothing' => [static fn (Container $scope): array => $scope->load(['id' => ArrayObject::class]), new ArrayObject()];
        yield 'nothing' => [static fn (): null => null, ['the application']];
    }

    public function test_null_reads_the_same_with_and_without_an_extension(): void
    {
        $parent = new Container();
        $parent->set('id', ['the application']);

        $plain = $parent->createScope();
        $plain->set('id', null);

        $extended = $parent->createScope();
        $extended->extendOwn('id', static fn (array $current): array => [...$current, 'extended']);
        $extended->set('id', null);

        self::assertSame($plain->get('id'), $extended->get('id'));
    }

    /**
     * Whether the application has the id too makes no difference.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_extension_goes_to_the_first_service_under_the_id(bool $applicationHasIt): void
    {
        $parent = new Container();
        $extension = static fn (array $current): array => [...$current, 'extended'];

        if ($applicationHasIt) {
            $parent->set('id', static fn (): array => ['the application']);
        }

        $scope = $parent->createScope();
        $applicationHasIt ? $scope->extendOwn('id', $extension) : $scope->extend('id', $extension);

        $scope->set('id', ['first']);
        $scope->set('id', ['second']);

        self::assertSame(['second'], $scope->get('id'));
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
