<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Framework\PluginStacks;

use Closure;
use Gacela\Container\Exception\ContainerException;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Event\Container\ServiceResolvedEvent;
use Gacela\Framework\Exception\PluginStackException;
use Gacela\Framework\Gacela;
use Gacela\Framework\Plugins\LazyPluginStack;
use Gacela\Framework\Plugins\PluginStack;
use GacelaTest\Feature\Framework\PluginStacks\Checkout\CheckoutFacade;
use GacelaTest\Feature\Framework\PluginStacks\Checkout\Discount;
use GacelaTest\Feature\Framework\PluginStacks\Checkout\FiveHundredOff;
use GacelaTest\Feature\Framework\PluginStacks\Checkout\TenPercentOff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_filter;
use function str_contains;

/**
 * An extension point declared in `gacela.php` and iterated by a module that
 * does not know who filled it.
 */
final class FeatureTest extends TestCase
{
    protected function tearDown(): void
    {
        Gacela::resetCache();
    }

    public function test_a_module_iterates_the_stack_it_did_not_fill(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
        });

        self::assertSame(900, (new CheckoutFacade())->priceOf(1000));
    }

    /**
     * Order is declaration order, and it is observable: ten percent off a
     * thousand then five hundred off is 400; the other way round it is 450.
     */
    public function test_the_plugins_run_in_the_order_they_were_declared(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class, FiveHundredOff::class]);
        });

        self::assertSame(400, (new CheckoutFacade())->priceOf(1000));
    }

    /**
     * The reason there is no second verb for contributing: calling the same one
     * again appends, seed first, so a later config source adds to a stack it
     * did not declare.
     */
    public function test_a_second_declaration_appends_rather_than_replaces(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $config->addPluginStack(Discount::class, [FiveHundredOff::class]);
        });

        self::assertSame(400, (new CheckoutFacade())->priceOf(1000));
    }

    public function test_an_empty_stack_leaves_the_value_alone(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, []);
        });

        self::assertSame(1000, (new CheckoutFacade())->priceOf(1000));
    }

    /**
     * `get(Discount::class)` means the thing registered under that id. The
     * stack took its place, so a consumer that type-hints one discount got a
     * collection.
     *
     * @param Closure(GacelaConfig): mixed $register
     */
    #[DataProvider('registrationsOfTheInterface')]
    public function test_a_stack_and_one_registered_implementation_live_side_by_side(Closure $register): void
    {
        $this->bootstrap(static function (GacelaConfig $config) use ($register): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $register($config);
        });

        self::assertInstanceOf(FiveHundredOff::class, Gacela::container()->get(Discount::class));
        self::assertSame(900, (new CheckoutFacade())->priceOf(1000));
    }

    /**
     * @return iterable<string, array{Closure(GacelaConfig): mixed}>
     */
    public static function registrationsOfTheInterface(): iterable
    {
        $build = static fn (): Discount => new FiveHundredOff();

        yield 'a binding' => [static fn (GacelaConfig $config): GacelaConfig => $config->addBinding(Discount::class, FiveHundredOff::class)];
        yield 'a lazy service' => [static fn (GacelaConfig $config): GacelaConfig => $config->addLazy(Discount::class, $build)];
        yield 'a factory' => [static fn (GacelaConfig $config): GacelaConfig => $config->addFactory(Discount::class, $build)];
        yield 'an alias' => [static fn (GacelaConfig $config): GacelaConfig => $config->addLazy('discount', $build)->addAlias(Discount::class, 'discount')];
        yield 'a definition' => [static fn (GacelaConfig $config): GacelaConfig => $config->loadDefinitions([Discount::class => FiveHundredOff::class])];
    }

    public function test_the_interface_can_be_registered_after_the_bootstrap(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
        });
        Gacela::container()->set(Discount::class, new FiveHundredOff());

        self::assertInstanceOf(FiveHundredOff::class, Gacela::container()->get(Discount::class));
        self::assertSame(900, (new CheckoutFacade())->priceOf(1000));
    }

    /**
     * A test replaces the extension point this way.
     */
    public function test_another_stack_registered_for_the_interface_replaces_the_declared_one(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
        });
        $container = Gacela::container();
        $container->set(Discount::class, new LazyPluginStack(Discount::class, [FiveHundredOff::class], $container));

        self::assertSame(500, (new CheckoutFacade())->priceOf(1000));
    }

    public function test_a_stack_that_was_read_cannot_be_replaced_and_the_error_names_the_interface(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
        });
        (new CheckoutFacade())->priceOf(1000);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("'" . Discount::class . "' is frozen");

        Gacela::container()->set(Discount::class, new LazyPluginStack(Discount::class, [FiveHundredOff::class], Gacela::container()));
    }

    /**
     * Reading the stack has nothing to do with the implementation beside it,
     * which can be expensive to build, or impossible.
     */
    public function test_reading_the_stack_does_not_build_the_implementation(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $config->addLazy(Discount::class, static fn (): never => throw new RuntimeException('built'));
        });

        self::assertSame(900, (new CheckoutFacade())->priceOf(1000));
    }

    public function test_a_listener_hears_of_the_interface_and_not_of_the_private_id(): void
    {
        $resolved = [];
        $this->bootstrap(static function (GacelaConfig $config) use (&$resolved): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $config->registerSpecificListener(ServiceResolvedEvent::class, static function (ServiceResolvedEvent $event) use (&$resolved): void {
                $resolved[] = $event->id();
            });
        });

        (new CheckoutFacade())->priceOf(1000);

        self::assertContains(Discount::class, $resolved);
        self::assertSame([], array_filter($resolved, static fn (string $id): bool => str_contains($id, 'plugin-stack')));
    }

    public function test_a_hook_on_the_interface_runs_when_a_factory_reads_the_stack(): void
    {
        $hooked = [];
        $this->bootstrap(static function (GacelaConfig $config) use (&$hooked): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $config->afterResolving(Discount::class, static function (object $resolved) use (&$hooked): void {
                $hooked[] = $resolved::class;
            });
        });

        (new CheckoutFacade())->priceOf(1000);

        self::assertContains(LazyPluginStack::class, $hooked);
    }

    /**
     * The private id is not a service anybody registered or can ask for.
     */
    public function test_a_stack_is_listed_and_counted_once(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
        });
        $container = Gacela::container();

        self::assertSame([Discount::class], $container->getRegisteredServices());
        self::assertSame(1, $container->stats()->registeredServices);

        (new CheckoutFacade())->priceOf(1000);
        self::assertSame(1, $container->stats()->frozenServices);

        $container->get(Discount::class);
        self::assertSame(1, $container->stats()->frozenServices);
    }

    /**
     * Once, whether the stack is read by its accessor or by the interface.
     */
    public function test_an_extension_of_the_interface_decorates_the_stack(): void
    {
        $extended = 0;
        $this->bootstrap(static function (GacelaConfig $config) use (&$extended): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $config->extendService(Discount::class, static function (PluginStack $stack) use (&$extended): PluginStack {
                ++$extended;

                return $stack;
            });
        });

        self::assertSame(900, (new CheckoutFacade())->priceOf(1000));
        self::assertInstanceOf(PluginStack::class, Gacela::container()->get(Discount::class));
        self::assertSame(1, $extended);
    }

    public function test_an_extension_of_the_interface_decorates_the_registered_implementation(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
            $config->addLazy(Discount::class, static fn (): Discount => new TenPercentOff());
            $config->extendService(Discount::class, static fn (Discount $discount): Discount => new FiveHundredOff());
        });

        self::assertInstanceOf(FiveHundredOff::class, Gacela::container()->get(Discount::class));
        self::assertSame(900, (new CheckoutFacade())->priceOf(1000));
    }

    public function test_the_interface_answers_with_the_stack_when_nothing_else_is_registered(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->addPluginStack(Discount::class, [TenPercentOff::class]);
        });

        self::assertInstanceOf(PluginStack::class, Gacela::container()->get(Discount::class));
    }

    /**
     * Asking for a stack nobody declared is a mistake worth naming, not a
     * silently empty collection that makes the extension point look broken.
     */
    public function test_asking_for_an_undeclared_stack_says_how_to_declare_it(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
        });

        $this->expectException(PluginStackException::class);
        // What is wrong, then how to fix it, in that order.
        $this->expectExceptionMessageMatches('/No plugin stack is declared for .*Discount.*addPluginStack/s');

        (new CheckoutFacade())->priceOf(1000);
    }

    private function bootstrap(callable $configFn): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($configFn): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false);
            $configFn($config);
        });
    }
}
