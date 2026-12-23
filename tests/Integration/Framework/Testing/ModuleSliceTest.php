<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Event\ClassResolver\ResolvedClassCreatedEvent;
use Gacela\Framework\Gacela;
use Gacela\Framework\Testing\GacelaTestCase;
use Gacela\Framework\Testing\ModuleDoubleException;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Billing\BillingFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Billing\BillingProvider;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Ordering\OrderingFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Ordering\OrderingFactory;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Ordering\OrderingProvider;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Pricing\Domain\PriceList;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Pricing\PricingConfig;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Pricing\PricingFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Pricing\PricingProvider;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Returns\ReturnsFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Returns\ReturnsProvider;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Settings\SettingsFacade;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Settings\SettingsProvider;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Clock\ClockInterface;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Clock\FrozenClock;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Clock\Timezone;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Money\CurrencyInterface;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Money\EuroCurrency;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Money\PoundCurrency;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Tax\TaxRateInterface;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shared\Tax\ZeroTaxRate;
use GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Shipping\ShippingFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;

use function array_map;
use function dirname;

/**
 * Testing one module with its neighbours replaced is the everyday test of a
 * modular application. Every primitive for it already existed; what did not was
 * one call that picks the right one per double and narrows the application to
 * the module under test.
 */
final class ModuleSliceTest extends GacelaTestCase
{
    private const FIXTURE_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'ModuleSliceFixture';

    public function test_the_module_answers_with_its_real_neighbours_when_nothing_is_doubled(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [CurrencyInterface::class => new EuroCurrency()]);

        self::assertSame('price:1000 shipping:500 tax:2100 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    /**
     * A pillar's *constructor* argument, which is the one seam the container's
     * lazy registry cannot fill: the class resolver builds a pillar from the
     * bindings and from nothing else. `gacela.php` binds no currency, so the
     * module cannot be built at all unless the double becomes one.
     */
    public function test_a_double_becomes_the_binding_a_pillar_constructor_is_built_from(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new PoundCurrency(),
        ]);

        self::assertSame('price:1000 shipping:500 tax:2100 currency:GBP', (new OrderingFacade())->quote('widget'));
    }

    /**
     * `gacela.php` merges onto the bootstrap closure, so what it registers for
     * an interface beats a binding or a lazy service written there. A binding
     * scoped to the pillars of the module under test does not lose.
     */
    #[DataProvider('providerClockDoubles')]
    public function test_a_double_beats_what_gacela_php_registers_for_a_factory_constructor(object|string $double): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            ClockInterface::class => $double,
        ]);

        self::assertSame('frozen', (new BillingFacade())->factoryDay());
    }

    /**
     * @return iterable<string, array{object|string}>
     */
    public static function providerClockDoubles(): iterable
    {
        yield 'an instance' => [new FrozenClock()];
        yield 'a class name' => [FrozenClock::class];
        yield 'a closure' => [static fn (): ClockInterface => new FrozenClock()];
    }

    public function test_a_double_beats_what_gacela_php_registers_for_a_config_constructor(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            ClockInterface::class => new FrozenClock(),
        ]);

        self::assertSame('frozen', (new BillingFacade())->configDay());
    }

    public function test_a_double_beats_what_gacela_php_registers_for_a_provider_constructor(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            ClockInterface::class => new FrozenClock(),
        ]);

        self::assertSame('frozen', (new BillingFacade())->providerDay());
    }

    public function test_a_double_keyed_by_a_concrete_class_beats_what_gacela_php_registers(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            Timezone::class => new Timezone('UTC'),
        ]);

        self::assertSame('UTC', (new BillingFacade())->timezone());
    }

    public function test_a_pillar_double_does_not_stop_the_doubles_after_it(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            PricingFacade::class => new PricingConfig(),
            ClockInterface::class => new FrozenClock(),
        ]);

        self::assertSame('frozen', (new BillingFacade())->factoryDay());
    }

    public function test_a_container_id_double_does_not_stop_the_doubles_after_it(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            BillingProvider::CLOCK => new FrozenClock(),
            ClockInterface::class => new FrozenClock(),
        ]);

        self::assertSame('frozen', (new BillingFacade())->factoryDay());
    }

    /**
     * A container id names a registered service, not a constructor parameter:
     * a `$`-prefixed key extends that id and leaves `$clock` arguments alone.
     */
    public function test_a_container_id_double_is_not_scoped_to_pillar_parameters(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            '$clock' => new FrozenClock(),
        ]);

        self::assertSame('system', (new BillingFacade())->factoryDay());
    }

    /**
     * Every double is scoped to every pillar of the module, and a pillar takes
     * only what its constructor asks for.
     */
    public function test_a_double_no_pillar_constructor_asks_for_leaves_the_pillars_alone(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, BillingFacade::class, doubles: [
            CurrencyInterface::class => new PoundCurrency(),
        ]);

        $billing = new BillingFacade();

        self::assertSame(
            ['system', 'system', 'system'],
            [$billing->factoryDay(), $billing->configDay(), $billing->providerDay()],
        );
    }

    /**
     * The other half of the same guard: naming a class that exists but is not a
     * Facade has to fail as loudly as naming one that does not exist at all.
     */
    public function test_slicing_a_module_named_by_a_class_that_is_not_a_facade_fails_loudly(): void
    {
        $this->expectException(ModuleDoubleException::class);
        $this->expectExceptionMessage(OrderingFactory::class);

        /** @psalm-suppress ArgumentTypeCoercion the wrong pillar is exactly the mistake under test */
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFactory::class, doubles: [CurrencyInterface::class => new EuroCurrency()]);
    }

    /**
     * The slice: discovery sees the module under test and nothing else, so
     * `doctor`, `list:modules` and the boundary assertions answer about one
     * module instead of about the whole application.
     */
    public function test_the_slice_narrows_module_discovery_to_the_module_under_test(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [CurrencyInterface::class => new EuroCurrency()]);

        self::assertSame(
            [dirname((string)(new ReflectionClass(OrderingFacade::class))->getFileName())],
            Config::getInstance()->getSetupGacela()->getAppModulePaths(),
        );
    }

    /**
     * A neighbour the module reaches through its Provider, which resolves it
     * from the locator.
     */
    public function test_a_facade_double_answers_where_the_provider_reaches_for_the_module(): void
    {
        $pricing = $this->createStub(PricingFacade::class);
        $pricing->method('priceOf')->willReturn(7);

        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            PricingFacade::class => $pricing,
        ]);

        self::assertSame('price:7 shipping:500 tax:2100 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    /**
     * The other way a module reaches a neighbour. Both go through the locator,
     * so one primitive covers them -- which is exactly what a caller should not
     * have to know.
     */
    public function test_a_facade_double_answers_where_a_service_map_accessor_reaches_for_the_module(): void
    {
        $shipping = $this->createStub(ShippingFacade::class);
        $shipping->method('costOf')->willReturn(42);

        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            ShippingFacade::class => $shipping,
        ]);

        self::assertSame('price:1000 shipping:42 tax:2100 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    /**
     * An interface the composition root answers rather than a module: the
     * container is the seam, and the double has to become a binding.
     */
    public function test_an_interface_double_becomes_a_container_binding(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            TaxRateInterface::class => new class() implements TaxRateInterface {
                public function basisPoints(): int
                {
                    return 0;
                }
            },
        ]);

        self::assertSame('price:1000 shipping:500 tax:0 currency:EUR', (new OrderingFacade())->quote('widget'));
        $this->assertBindingRegistered(TaxRateInterface::class);
    }

    /**
     * A container id is a string nobody can reflect on, and it is how a Provider
     * names what it provides -- which is also the one thing an application-level
     * binding cannot reach, because the Provider registers after it.
     */
    public function test_a_container_id_double_replaces_what_the_provider_registers(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            OrderingProvider::TAX_RATE => new class() implements TaxRateInterface {
                public function basisPoints(): int
                {
                    return 1;
                }
            },
        ]);

        self::assertSame('price:1000 shipping:500 tax:1 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    #[DataProvider('plainValues')]
    public function test_a_container_id_double_can_be_a_plain_value(mixed $double): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, SettingsFacade::class, doubles: [
            SettingsProvider::BUILT => $double,
            SettingsProvider::PLAIN => $double,
        ]);

        self::assertSame([$double, $double], (new SettingsFacade())->provided());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function plainValues(): iterable
    {
        yield 'a string' => ['a double'];
        yield 'an empty string' => [''];
        yield 'a function name' => ['strtolower'];
        yield 'a driver name PHP reads as a class' => ['pdo'];
        yield 'a word PHP reads as an interface' => ['iterator'];
        yield 'an int' => [0];
        yield 'false' => [false];
        yield 'an array' => [['a', 'b']];
        yield 'an empty array' => [[]];
    }

    /**
     * An extension that answers null keeps the service it was handed, so the
     * real one would be used without a word.
     */
    #[DataProvider('nullDoubles')]
    public function test_a_container_id_double_cannot_be_null(mixed $double): void
    {
        $this->expectException(ModuleDoubleException::class);
        $this->expectExceptionMessage('The double for "' . SettingsProvider::BUILT . '" is null');

        $this->bootstrapModule(self::FIXTURE_DIR, SettingsFacade::class, doubles: [SettingsProvider::BUILT => $double]);
        (new SettingsFacade())->provided();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nullDoubles(): iterable
    {
        yield 'a value' => [null];
        yield 'a closure' => [static fn (): mixed => null];
    }

    /**
     * A class-string value is a binding rather than an instance override: the
     * container is what turns it into an object.
     */
    public function test_a_class_string_double_becomes_a_container_binding(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            TaxRateInterface::class => ZeroTaxRate::class,
        ]);

        self::assertSame('price:1000 shipping:500 tax:0 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    public function test_a_callable_double_becomes_a_container_binding(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            TaxRateInterface::class => static fn (): TaxRateInterface => new ZeroTaxRate(),
        ]);

        self::assertSame('price:1000 shipping:500 tax:0 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    /**
     * The Provider of the module registers after the application does, so these
     * ids are answered by what it builds, not by what a bootstrap registers.
     */
    public function test_a_double_wins_over_what_the_modules_own_provider_builds(): void
    {
        $pricing = $this->createStub(PricingFacade::class);
        $pricing->method('priceOf')->willReturn(7);

        $this->bootstrapModule(self::FIXTURE_DIR, ReturnsFacade::class, doubles: [
            PricingFacade::class => $pricing,
            TaxRateInterface::class => ZeroTaxRate::class,
        ]);

        self::assertSame('price:7 tax:0 note:from the provider reason:none', (new ReturnsFacade())->refund('widget'));
    }

    /**
     * The swap of a pillar drops the containers of the modules, and must keep
     * the one that knows the doubles.
     */
    public function test_a_double_wins_beside_the_double_of_a_pillar(): void
    {
        $pillar = new class() extends AbstractFactory {
        };

        $this->bootstrapModule(self::FIXTURE_DIR, ReturnsFacade::class, doubles: [
            TaxRateInterface::class => ZeroTaxRate::class,
            ShippingFacade::class => $pillar,
        ]);
        self::assertSame('price:1000 tax:0 note:from the provider reason:none', (new ReturnsFacade())->refund('widget'));

        $this->swapModuleFactory(ShippingFacade::class, $pillar);
        self::assertSame('price:1000 tax:0 note:from the provider reason:none', (new ReturnsFacade())->refund('widget'));
    }

    public function test_a_double_wins_for_a_plugin_that_uses_the_module(): void
    {
        $seen = '';

        $this->bootstrapModule(
            self::FIXTURE_DIR,
            ReturnsFacade::class,
            doubles: [TaxRateInterface::class => ZeroTaxRate::class],
            configFn: static function (GacelaConfig $config) use (&$seen): void {
                $config->addPlugin(static function () use (&$seen): void {
                    $seen = (new ReturnsFacade())->refund('widget');
                });
            },
        );

        self::assertSame('price:1000 tax:0 note:from the provider reason:none', $seen);
    }

    /**
     * A mock that is built twice waits for its call on the wrong one.
     */
    public function test_a_closure_double_is_called_once_for_a_module(): void
    {
        $calls = 0;

        $this->bootstrapModule(self::FIXTURE_DIR, ReturnsFacade::class, doubles: [
            ReturnsProvider::NOTE => static function () use (&$calls): string {
                return 'call ' . ++$calls;
            },
        ]);

        self::assertSame('price:1000 tax:2100 note:call 1 reason:none', (new ReturnsFacade())->refund('widget'));
        self::assertSame(1, $calls);
    }

    #[TestWith([PricingFacade::class])]
    #[TestWith([TaxRateInterface::class])]
    public function test_a_type_that_stands_for_itself_leaves_what_the_provider_builds(string $type): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, ReturnsFacade::class, doubles: [$type => $type]);

        self::assertSame('price:1000 tax:2100 note:from the provider reason:none', (new ReturnsFacade())->refund('widget'));
    }

    #[TestWith(['broken'])]
    #[TestWith([ReturnsProvider::REASON], 'the same as its id')]
    public function test_a_double_wins_over_a_dependency_that_the_provider_leaves_out(string $reason): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, ReturnsFacade::class, doubles: [ReturnsProvider::REASON => $reason]);

        self::assertSame('price:1000 tax:2100 note:from the provider reason:' . $reason, (new ReturnsFacade())->refund('widget'));
    }

    /**
     * Which module is used first, or a look at the double, changes nothing.
     */
    public function test_a_double_wins_after_the_test_read_it_from_the_container(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, ReturnsFacade::class, doubles: [TaxRateInterface::class => ZeroTaxRate::class]);

        self::assertInstanceOf(ZeroTaxRate::class, Gacela::get(TaxRateInterface::class));
        self::assertSame('price:1000 tax:0 note:from the provider reason:none', (new ReturnsFacade())->refund('widget'));
    }

    public function test_a_double_wins_when_the_application_has_the_container_id_too(): void
    {
        $this->bootstrapModule(
            self::FIXTURE_DIR,
            ReturnsFacade::class,
            doubles: [ReturnsProvider::NOTE => 'the double'],
            configFn: static fn (GacelaConfig $config): GacelaConfig => $config->addLazy(
                ReturnsProvider::NOTE,
                static fn (): object => (object) ['from' => 'the application'],
            ),
        );

        self::assertSame('price:1000 tax:2100 note:the double reason:none', (new ReturnsFacade())->refund('widget'));
        self::assertSame('the double', Gacela::container()->get(ReturnsProvider::NOTE));
    }

    /**
     * A Factory double is keyed by the Facade whose module it replaces, and the
     * value's own type is what says which pillar is meant. `PricingFactory` is
     * final, so the double is a standalone `AbstractFactory`.
     */
    public function test_a_factory_double_replaces_the_neighbours_factory(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            PricingFacade::class => new class() extends AbstractFactory {
                public function createPriceList(): PriceList
                {
                    return new PriceList(['widget' => 3]);
                }
            },
        ]);

        self::assertSame('price:3 shipping:500 tax:2100 currency:EUR', (new OrderingFacade())->quote('widget'));
    }

    public function test_a_config_double_replaces_the_neighbours_config(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            PricingFacade::class => new class() extends PricingConfig {
                public function currency(): string
                {
                    return 'CHF';
                }
            },
        ]);

        self::assertSame('CHF', (new PricingFacade())->currency());
    }

    public function test_a_provider_double_replaces_the_neighbours_provider(): void
    {
        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            PricingFacade::class => new class() extends PricingProvider {
                public function provideModuleDependencies(Container $container): void
                {
                    $container->set(self::CATALOGUE_NAME, 'the doubled catalogue');
                }
            },
        ]);

        self::assertSame('the doubled catalogue', (new PricingFacade())->catalogueName());
    }

    /**
     * The acceptance criterion, at the framework level: a neighbour that is
     * doubled is never built. The events say so; trusting the setup would not.
     */
    public function test_a_doubled_neighbour_never_has_its_pillars_built(): void
    {
        $pricing = $this->createStub(PricingFacade::class);
        $pricing->method('priceOf')->willReturn(7);

        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            PricingFacade::class => $pricing,
        ]);

        (new OrderingFacade())->quote('widget');

        self::assertNotContains('Pricing', $this->modulesWhoseClassesWereBuilt());
        self::assertContains('Ordering', $this->modulesWhoseClassesWereBuilt());
    }

    /**
     * Composed with the narrowing rather than replacing it, so a slice can still
     * configure the application it is a slice of.
     */
    public function test_the_bootstrap_closure_runs_and_keeps_the_narrowing(): void
    {
        $this->bootstrapModule(
            self::FIXTURE_DIR,
            OrderingFacade::class,
            doubles: [CurrencyInterface::class => new EuroCurrency()],
            configFn: static function (GacelaConfig $config): void {
                $config->addLazy(TaxRateInterface::class, static fn (): TaxRateInterface => new ZeroTaxRate());
            },
        );

        self::assertSame('price:1000 shipping:500 tax:0 currency:EUR', (new OrderingFacade())->quote('widget'));
        self::assertCount(1, Config::getInstance()->getSetupGacela()->getAppModulePaths());
    }

    /**
     * The same guard `swapModuleFactory()` has, for the same reason: a pillar
     * double is registered under the key its module's own class would take, and
     * only a Facade names a module.
     */
    public function test_a_pillar_double_keyed_by_something_that_is_not_a_facade_fails_loudly(): void
    {
        $this->expectException(ModuleDoubleException::class);
        $this->expectExceptionMessage(OrderingFactory::class);

        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
            CurrencyInterface::class => new EuroCurrency(),
            OrderingFactory::class => new class() extends AbstractFactory {},
        ]);
    }

    /**
     * The bogus double this *can* detect: an object that is not an instance of
     * the class it is registered under would be handed to a consumer that
     * type-hints the real one, and the resulting TypeError names neither the
     * test nor the double.
     */
    public function test_a_double_that_is_not_an_instance_of_the_class_it_replaces_fails_loudly(): void
    {
        try {
            $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [
                CurrencyInterface::class => new EuroCurrency(),
                PricingFacade::class => new ZeroTaxRate(),
            ]);
        } catch (ModuleDoubleException $moduleDoubleException) {
            $message = $moduleDoubleException->getMessage();

            // What was asked for, what arrived, and what to do about it.
            self::assertStringContainsString(PricingFacade::class, $message);
            self::assertStringContainsString(ZeroTaxRate::class, $message);
            self::assertStringContainsString('a stub of it, a subclass, or another implementation', $message);
            self::assertStringContainsString('handed to whoever asks for that type', $message);

            return;
        }

        self::fail('A double that is not an instance of its key was accepted.');
    }

    #[DataProvider('unusableForAType')]
    public function test_a_double_that_can_never_be_an_instance_fails_loudly(mixed $double, string $named): void
    {
        $this->expectException(ModuleDoubleException::class);
        $this->expectExceptionMessage('The double for "' . CurrencyInterface::class . '" is ' . $named);

        $this->bootstrapModule(self::FIXTURE_DIR, OrderingFacade::class, doubles: [CurrencyInterface::class => $double]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function unusableForAType(): iterable
    {
        yield 'the name of another class' => [ZeroTaxRate::class, 'a ' . ZeroTaxRate::class];
        yield 'a string that names no class' => ['EUR', 'a value of type string'];
        yield 'an array' => [[], 'a value of type array'];
        yield 'null' => [null, 'null'];
    }

    /**
     * The Facade is the name a consumer knows, and naming anything else leaves
     * a double nothing would ever read.
     */
    public function test_slicing_a_module_that_is_not_named_by_a_facade_fails_loudly(): void
    {
        $this->expectException(ModuleDoubleException::class);
        $this->expectExceptionMessage('There is no class');

        /** @psalm-suppress ArgumentTypeCoercion,UndefinedClass a typo is the mistake under test */
        $this->bootstrapModule(self::FIXTURE_DIR, 'App\Nope\NopeFacade');
    }

    /**
     * The names of the modules whose classes the resolver built since the
     * bootstrap.
     *
     * @return list<string>
     */
    private function modulesWhoseClassesWereBuilt(): array
    {
        return array_map(
            static fn (ResolvedClassCreatedEvent $event): string => $event->classInfo()->getModuleName(),
            $this->recordedGacelaEventsOf(ResolvedClassCreatedEvent::class),
        );
    }
}
