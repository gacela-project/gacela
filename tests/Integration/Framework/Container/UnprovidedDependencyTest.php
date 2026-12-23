<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use Gacela\Framework\Container\Container;
use Gacela\Framework\Container\UnprovidedDependency;
use GacelaTest\Fixtures\StringValue;
use GacelaTest\Fixtures\StringValueInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /**
     * It exists, so it is no typo: what is missing is the binding.
     */
    public function test_an_unbound_interface_is_reported_with_the_binding_to_add(): void
    {
        $notices = $this->noticesFor(StringValueInterface::class);

        self::assertCount(1, $notices);
        // With the leading backslash, a line that is pasted below a namespace works.
        self::assertStringContainsString('$config->addBinding(\\' . StringValueInterface::class . '::class, YourImplementation::class)', $notices[0]);
        self::assertStringContainsString('$container->set(\\' . StringValueInterface::class . '::class, null)', $notices[0]);
        self::assertStringNotContainsString('Did you mean?', $notices[0]);
    }

    /**
     * What a forgotten `use` line in gacela.php leaves: the container answers
     * with null for it, and nobody said a word.
     */
    #[TestWith(['App\\PaymentGateway', 'FakeGateway', false])]
    #[TestWith(['App\\PaymentGateway', 'FakeGateway', true])]
    #[TestWith(['an id', 'CLOCK', false], 'another id, which only an alias can name')]
    #[TestWith(['an interface', StringValueInterface::class, false], 'an interface, which only an alias can name')]
    public function test_a_binding_to_something_that_is_not_a_class_is_reported(string $id, string $boundTo, bool $inAScope): void
    {
        $notices = $this->noticesFor($id, $inAScope);

        self::assertCount(1, $notices);
        self::assertStringContainsString('it is bound to "' . $boundTo . '", which is not a class', $notices[0]);
        self::assertStringContainsString('For another id, use addAlias().', $notices[0]);
        self::assertStringNotContainsString('set it in the Provider', $notices[0]);
    }

    /**
     * The module said that it goes without, whatever gacela.php binds.
     */
    public function test_a_null_of_the_module_is_an_answer_over_a_broken_binding(): void
    {
        self::assertSame([], $this->noticesFor('App\\PaymentGateway', inAScope: true, nullInTheScope: true));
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
    private function noticesFor(string $id, bool $inAScope = false, bool $nullInTheScope = false): array
    {
        $container = new Container();
        $container->set('CLOCK', new StringValue('now'));
        $container->set('optional', null);
        $container->set('lazy optional', static fn (): ?string => null);
        $container->set('2024', null);
        $container->alias('optional alias', 'optional');
        $container->alias('optional alias alias', 'optional alias');
        $container->bind('App\\PaymentGateway', 'FakeGateway');
        $container->bind('an id', 'CLOCK');
        $container->bind('an interface', StringValueInterface::class);
        $container->alias('dangling', 'nowhere');
        $container->alias('one', 'two');
        $container->alias('two', 'one');

        $asked = $inAScope ? $container->createScope() : $container;
        if ($nullInTheScope) {
            $asked->set($id, null);
        }

        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            UnprovidedDependency::report('App\ShopFactory', $id, $asked);
        } finally {
            restore_error_handler();
        }

        return $notices;
    }
}
