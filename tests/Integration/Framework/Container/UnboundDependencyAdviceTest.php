<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use Closure;
use Gacela\Container\Exception\DependencyNotFoundException;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Container\UnboundDependencyAdvice;
use GacelaTest\Fixtures\StringValueInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function iterator_to_array;

final class UnboundDependencyAdviceTest extends TestCase
{
    /**
     * @param Closure(Container): mixed $resolve
     */
    #[DataProvider('resolvingProvider')]
    public function test_an_unbound_interface_is_answered_with_gacelas_own_binding(Closure $resolve): void
    {
        try {
            $resolve(new Container());
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            $message = $dependencyNotFoundException->getMessage();
            self::assertStringContainsString(
                "Bind it to a concrete class in gacela.php:\n  \$config->addBinding(StringValueInterface::class, YourImplementation::class);",
                $message,
            );
            self::assertStringContainsString('gacela/blob/main/docs/container-configuration.md', $message);
            self::assertStringNotContainsString('$container->bind(', $message);
            self::assertStringNotContainsString('gacela-project/container/', $message);
            self::assertInstanceOf(DependencyNotFoundException::class, $dependencyNotFoundException->getPrevious());

            return;
        }

        self::fail('An unbound interface must not resolve.');
    }

    /**
     * @return iterable<string, array{Closure(Container): mixed}>
     */
    public static function resolvingProvider(): iterable
    {
        yield 'get()' => [static fn (Container $container): mixed => $container->get(NeedsAnUnboundInterface::class)];
        yield 'getOrFail()' => [static fn (Container $container): mixed => $container->getOrFail(NeedsAnUnboundInterface::class)];
        yield 'make()' => [static fn (Container $container): mixed => $container->make(NeedsAnUnboundInterface::class)];
        yield 'tagged()' => [static fn (Container $container): mixed => iterator_to_array(self::tagging($container)->tagged('needy'))];
        yield 'taggedByKey()' => [static fn (Container $container): mixed => self::tagging($container)->taggedByKey('needy', 'only')];
        yield 'resolve()' => [static fn (Container $container): mixed => $container->resolve(static fn (StringValueInterface $value): string => $value->value())];
    }

    public function test_tagged_services_keep_their_keys_and_order(): void
    {
        $container = new Container();
        $container->set('one', 1);
        $container->set('two', 2);
        $container->tag(['b' => 'two', 'a' => 'one'], 'numbers');

        self::assertSame(['b' => 2, 'a' => 1], iterator_to_array($container->tagged('numbers')));
    }

    public function test_the_message_still_names_who_needed_it(): void
    {
        $this->expectException(DependencyNotFoundException::class);
        $this->expectExceptionMessage('Needed by parameter $value of ' . NeedsAnUnboundInterface::class . '::__construct()');

        (new Container())->make(NeedsAnUnboundInterface::class);
    }

    public function test_a_message_without_the_packages_advice_is_left_alone(): void
    {
        $exception = DependencyNotFoundException::unresolvableId('an-id');

        self::assertSame($exception, UnboundDependencyAdvice::applyTo($exception));
    }

    private static function tagging(Container $container): Container
    {
        $container->tag(['only' => NeedsAnUnboundInterface::class], 'needy');

        return $container;
    }
}
