<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use Gacela\Framework\Container\Container;
use Gacela\Framework\Container\UnprovidedDependency;
use GacelaTest\Fixtures\StringValue;
use GacelaTest\Fixtures\StringValueInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function restore_error_handler;
use function set_error_handler;

use const E_USER_DEPRECATED;

final class UnprovidedDependencyTest extends TestCase
{
    public function test_a_mistyped_id_is_reported_with_the_one_it_resembles(): void
    {
        $notices = $this->noticesFor('CLOK');

        self::assertCount(1, $notices);
        self::assertStringContainsString('App\ShopFactory asked for the provided dependency "CLOK"', $notices[0]);
        self::assertStringContainsString('will throw in 3.0', $notices[0]);
        self::assertStringContainsString("\$container->set('CLOK', null)", $notices[0]);
        self::assertStringContainsString("Did you mean?\n  - CLOCK", $notices[0]);
    }

    public function test_an_id_that_resembles_nothing_gets_no_suggestion(): void
    {
        $notices = $this->noticesFor('zzz');

        self::assertCount(1, $notices);
        self::assertStringNotContainsString('Did you mean?', $notices[0]);
    }

    public function test_an_unbound_interface_is_reported(): void
    {
        self::assertCount(1, $this->noticesFor(StringValueInterface::class));
    }

    public function test_an_alias_of_nothing_is_reported(): void
    {
        self::assertCount(1, $this->noticesFor('dangling'));
    }

    #[DataProvider('answeredProvider')]
    public function test_an_id_the_container_answers_is_not_reported(string $id): void
    {
        self::assertSame([], $this->noticesFor($id));
        self::assertSame([], $this->noticesFor($id, inAScope: true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answeredProvider(): iterable
    {
        yield 'a null somebody registered' => ['optional'];
        yield 'a closure that returns null' => ['lazy optional'];
        yield 'a concrete class nobody registered' => [Container::class];
        yield 'a registered service' => ['CLOCK'];
        yield 'an alias of a registered null' => ['optional alias'];
        yield 'an alias of that alias' => ['optional alias alias'];
        yield 'a null under a numeric id' => ['2024'];
    }

    /**
     * @return list<string>
     */
    private function noticesFor(string $id, bool $inAScope = false): array
    {
        $container = new Container();
        $container->set('CLOCK', new StringValue('now'));
        $container->set('optional', null);
        $container->set('lazy optional', static fn (): ?string => null);
        $container->set('2024', null);
        $container->alias('optional alias', 'optional');
        $container->alias('optional alias alias', 'optional alias');
        $container->alias('dangling', 'nowhere');
        $container->alias('one', 'two');
        $container->alias('two', 'one');

        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            UnprovidedDependency::report('App\ShopFactory', $id, $inAScope ? $container->createScope() : $container);
        } finally {
            restore_error_handler();
        }

        return $notices;
    }
}
