<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use DateTime;
use Gacela\Framework\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A Provider can set a string or a number, and `extendService()` reaches what a
 * Provider sets. The container behind this one refuses such a value.
 */
final class ExtendPlainValueTest extends TestCase
{
    #[DataProvider('plainValues')]
    public function test_a_waiting_extension_receives_the_value_that_is_set(mixed $value): void
    {
        $container = new Container();
        $container->extend('id', static fn (mixed $current): array => ['extended', $current]);
        $container->set('id', $value);

        self::assertSame(['extended', $value], $container->get('id'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function plainValues(): iterable
    {
        $className = DateTime::class;

        yield 'a string' => ['https://example.com'];
        yield 'a string that names a function' => ['strtolower'];
        yield 'an int' => [0];
        yield 'false' => [false];
        yield 'an array' => [['a']];
        yield 'an array that is callable' => [[$className, 'getLastErrors']];
    }

    /**
     * The application container gets what `extendService()` declared this way.
     */
    public function test_an_extension_given_to_the_constructor_receives_a_plain_value(): void
    {
        $container = new Container([], ['id' => [static fn (mixed $current): array => ['extended', $current]]]);
        $container->set('id', 'https://example.com');

        self::assertSame(['extended', 'https://example.com'], $container->get('id'));
    }

    public function test_an_extension_of_an_alias_receives_a_plain_value(): void
    {
        $container = new Container();
        $container->alias('short', 'id');
        $container->extend('short', static fn (mixed $current): array => ['extended', $current]);
        $container->set('id', 'text');

        self::assertSame(['extended', 'text'], $container->get('id'));
    }

    public function test_null_stays_null(): void
    {
        $container = new Container();
        $container->extend('id', static fn (mixed $current): array => ['extended', $current]);
        $container->set('id', null);

        self::assertNull($container->get('id'));
    }
}
