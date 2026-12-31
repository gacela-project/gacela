<?php

declare(strict_types=1);

namespace Gacela\Framework\Testing;

use Closure;
use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFacade;
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\ClassResolver\AbstractClassResolver;
use Gacela\Framework\ClassResolver\Config\ConfigResolver;
use Gacela\Framework\ClassResolver\Factory\FactoryResolver;
use Gacela\Framework\ClassResolver\Provider\ProviderResolver;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Event\Container\BindingRegisteredEvent;
use Gacela\Framework\Event\Container\ServiceResolvedEvent;
use Gacela\Framework\Event\GacelaEventInterface;
use Gacela\Framework\Exception\GacelaNotBootstrappedException;
use Gacela\Framework\Gacela;
use PHPUnit\Exception as PHPUnitException;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WeakMap;

use function array_filter;
use function array_map;
use function array_values;
use function class_exists;
use function dirname;
use function implode;
use function interface_exists;
use function is_object;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function sprintf;

/**
 * Base class for tests that bootstrap a Gacela application. Each bootstrap
 * starts from a clean in-memory state, and tearDown() drops all Gacela
 * singletons.
 *
 * Every bootstrap also records the framework lifecycle events, which the
 * container assertions read:
 *
 * ```php
 * final class CheckoutTest extends GacelaTestCase
 * {
 *     public function test_facade_resolves_payment_gateway(): void
 *     {
 *         $this->bootstrapGacelaWithConfig(__DIR__, ['retries' => 3]);
 *
 *         (new CheckoutFacade())->pay();
 *
 *         $this->assertServiceResolved(PaymentGateway::class);
 *     }
 * }
 * ```
 */
abstract class GacelaTestCase extends TestCase
{
    use ContainerFixture;

    /** @var list<GacelaEventInterface> */
    private array $recordedGacelaEvents = [];

    protected function tearDown(): void
    {
        $this->resetContainer();
        $this->recordedGacelaEvents = [];
    }

    /**
     * Bootstrap Gacela from a clean in-memory state, recording all
     * framework lifecycle events dispatched from this bootstrap onwards.
     *
     * @param null|Closure(GacelaConfig):void $configFn
     */
    protected function bootstrapGacela(string $appRootDir, ?Closure $configFn = null): void
    {
        $this->recordedGacelaEvents = [];

        Gacela::bootstrap($appRootDir, function (GacelaConfig $config) use ($configFn): void {
            $config->resetInMemoryCache();
            $config->registerGenericListener(function (GacelaEventInterface $event): void {
                $this->recordedGacelaEvents[] = $event;
            });

            if ($configFn instanceof Closure) {
                $configFn($config);
            }
        });
    }

    /**
     * Bootstrap one module with its neighbours replaced.
     *
     * ```php
     * $this->bootstrapModule(__DIR__, InvoiceFacade::class, doubles: [
     *     BillingFacade::class => $this->createStub(BillingFacade::class),
     *     PaymentGatewayInterface::class => new FakeGateway(),
     * ]);
     * ```
     *
     * Module discovery is narrowed to the module the Facade names. Each double is
     * applied according to its key:
     *
     * - an `AbstractFactory`, `AbstractConfig` or `AbstractProvider` instance
     *   replaces that pillar of the module its key's Facade names, like
     *   {@see ContainerFixture::swapModuleFactory()};
     * - a class or interface answers wherever that type is asked for: a pillar
     *   constructor argument, `Container::get()`, `getProvidedDependency()` or
     *   `#[ServiceMap]`;
     * - a container id replaces that id wherever it is registered.
     *
     * The last two also replace what the module's own Provider registers under the
     * same key.
     *
     * A `final` neighbour Facade cannot be doubled for a consumer that type-hints
     * it. Replace that neighbour's Factory instead.
     *
     * An object that is not an instance of the class or interface it is registered
     * under fails here. A double the module does not depend on is not detected.
     *
     * Bootstraps once, like {@see bootstrapGacela()}; `tearDown()` drops it.
     *
     * @param class-string                    $facadeClass the module under test
     * @param array<string, mixed>            $doubles     class, interface or container id => its replacement
     * @param null|Closure(GacelaConfig):void $configFn    composed with the narrowing, not instead of it
     */
    protected function bootstrapModule(
        string $appRootDir,
        string $facadeClass,
        array $doubles = [],
        ?Closure $configFn = null,
    ): void {
        $moduleDir = $this->moduleDirectoryOf($facadeClass, $appRootDir);

        /** @var mixed $double */
        foreach ($doubles as $id => $double) {
            $this->assertDoubleIsUsableAs(Container::idOfKey($id), $double);
        }

        $this->bootstrapGacela($appRootDir, static function (GacelaConfig $config) use ($doubles, $configFn): void {
            $services = [];
            /** @var mixed $double */
            foreach ($doubles as $key => $double) {
                if (self::isPillarDouble($double)) {
                    continue;
                }

                $id = Container::idOfKey($key);
                [$replacement, $extension] = self::servicesFor($id, $double);
                self::registerDoubleIn($config, $id, $double, $extension);

                // A type that stands for itself leaves what builds it.
                if ($double !== $id || (!class_exists($id) && !interface_exists($id, false))) {
                    $services[$id] = $replacement;
                }
            }

            // As the first plugin: the next one may use the module already.
            $config->addPlugin(static function (Container $container) use ($services): void {
                self::replaceInProviders($container, $services);
            });

            if ($configFn instanceof Closure) {
                $configFn($config);
            }
        });

        $this->narrowModulePathsTo($moduleDir);
        $this->applyResolvedClassDoubles($doubles);
        $this->scopeDoublesToPillarsOf($facadeClass, $doubles);
    }

    /**
     * Bootstrap Gacela with the given config key-values, the most common
     * override needed in tests.
     *
     * @param array<string,mixed> $configKeyValues
     */
    protected function bootstrapGacelaWithConfig(string $appRootDir, array $configKeyValues): void
    {
        $this->bootstrapGacela($appRootDir, static function (GacelaConfig $config) use ($configKeyValues): void {
            $config->addAppConfigKeyValues($configKeyValues);
        });
    }

    /**
     * All framework lifecycle events recorded since the last bootstrap.
     *
     * @return list<GacelaEventInterface>
     */
    protected function recordedGacelaEvents(): array
    {
        return $this->recordedGacelaEvents;
    }

    /**
     * The recorded events of one type, in dispatch order.
     *
     * @template T of GacelaEventInterface
     *
     * @param class-string<T> $eventClass
     *
     * @return list<T>
     */
    protected function recordedGacelaEventsOf(string $eventClass): array
    {
        /** @var list<T> */
        return array_values(array_filter(
            $this->recordedGacelaEvents,
            static fn (GacelaEventInterface $event): bool => $event instanceof $eventClass,
        ));
    }

    /**
     * Assert that an event of the given class was dispatched since the last
     * bootstrap, whether the framework or the application dispatched it.
     *
     * ```php
     * $this->bootstrapGacela(__DIR__);
     *
     * (new BillingFacade())->issueInvoice('acme', 10_000);
     *
     * $this->assertEventDispatched(InvoiceIssuedEvent::class);
     * ```
     *
     * A parent class or an interface matches every event below it. To assert on a
     * payload use {@see recordedGacelaEventsOf()}.
     *
     * @param class-string<GacelaEventInterface> $eventClass
     */
    protected function assertEventDispatched(string $eventClass): void
    {
        $this->assertGacelaEventsAreBeingRecorded();

        self::assertNotSame([], $this->recordedGacelaEventsOf($eventClass), sprintf(
            'No "%s" was dispatched. Dispatched: %s.',
            $eventClass,
            $this->dispatchedClassList(),
        ));
    }

    /**
     * Assert that the container instantiated the given service id since
     * the last bootstrap.
     */
    protected function assertServiceResolved(string $serviceId): void
    {
        $this->assertGacelaEventsAreBeingRecorded();

        self::assertContains(
            $serviceId,
            array_map(
                static fn (ServiceResolvedEvent $event): string => $event->id(),
                $this->recordedGacelaEventsOf(ServiceResolvedEvent::class),
            ),
            sprintf('Service "%s" was not resolved by the container.', $serviceId),
        );
    }

    /**
     * Assert that a binding/alias/contextual binding was registered under
     * the given id since the last bootstrap.
     */
    protected function assertBindingRegistered(string $id): void
    {
        $this->assertGacelaEventsAreBeingRecorded();

        self::assertContains(
            $id,
            array_map(
                static fn (BindingRegisteredEvent $event): string => $event->id(),
                $this->recordedGacelaEventsOf(BindingRegisteredEvent::class),
            ),
            sprintf('Binding "%s" was not registered in the container.', $id),
        );
    }

    /**
     * The message of an assertion that was expected to fail, for testing
     * assertions of your own.
     *
     * ```php
     * $message = self::failureMessageOf(fn () => $this->assertInvoicePaid($invoice));
     * self::assertStringContainsString('INV-1', $message);
     * ```
     *
     * Only `PHPUnit\Exception` is caught, so the project's own exceptions, a skip
     * and an incomplete pass through. An assertion that passes fails the test.
     *
     * @param Closure():mixed $assertion
     */
    protected static function failureMessageOf(Closure $assertion): string
    {
        try {
            $assertion();
        } catch (PHPUnitException $phpUnitException) {
            if ($phpUnitException instanceof SkippedTest || $phpUnitException instanceof IncompleteTest) {
                throw $phpUnitException;
            }

            return $phpUnitException->getMessage();
        }

        self::fail('The assertion was expected to fail, and passed.');
    }

    /**
     * The directory the module under test lives in. Fails when the class is not a
     * Facade.
     *
     * @param class-string $facadeClass
     */
    private function moduleDirectoryOf(string $facadeClass, string $appRootDir): string
    {
        if (!class_exists($facadeClass) || !is_subclass_of($facadeClass, AbstractFacade::class)) {
            throw ModuleDoubleException::notAFacade($facadeClass);
        }

        $file = (new ReflectionClass($facadeClass))->getFileName();

        // Reflection types the file as possibly `false`. The application root is
        // the safe fallback: a path built from `false` would be the working
        // directory.
        return is_string($file) ? dirname($file) : $appRootDir;
    }

    /**
     * Point module discovery at the module under test only.
     *
     * Done after the bootstrap, because `gacela.php` merges onto the closure and
     * its own module paths would overwrite a narrowing written there.
     */
    private function narrowModulePathsTo(string $moduleDir): void
    {
        $setup = Config::getInstance()->getSetupGacela();

        if ($setup instanceof SetupGacela) {
            $setup->setAppModulePaths([$moduleDir]);
        }
    }

    /**
     * Without this check, a double that is not an instance of its key fails at the
     * call site, with a TypeError that names neither the test nor the id.
     */
    private function assertDoubleIsUsableAs(string $id, mixed $double): void
    {
        // The swap already refuses a pillar double whose key is not a Facade.
        if (self::isPillarDouble($double) || $double instanceof Closure) {
            return;
        }

        if (!class_exists($id) && !interface_exists($id, false)) {
            if ($double === null) {
                throw ModuleDoubleException::isNull($id);
            }

            return;
        }

        if (!is_object($double) && !is_string($double) || !is_a($double, $id, true)) {
            throw ModuleDoubleException::notAnInstanceOf($id, $double);
        }
    }

    /**
     * The resolver derives a pillar's key from the module's Facade. Under any other
     * key the double would never be read, so it is refused.
     *
     * @param AbstractConfig|AbstractFactory|AbstractProvider $double
     */
    private function swapModulePillarDouble(string $id, object $double): void
    {
        $this->assertNamesAFacade($id);

        if ($double instanceof AbstractFactory) {
            $this->swapModuleFactory($id, $double);
        } elseif ($double instanceof AbstractConfig) {
            $this->swapModuleConfig($id, $double);
        } else {
            $this->swapModuleProvider($id, $double);
        }
    }

    /**
     * @phpstan-assert class-string<AbstractFacade<AbstractFactory>> $className
     *
     * @psalm-assert class-string<AbstractFacade<AbstractFactory>> $className
     */
    private function assertNamesAFacade(string $className): void
    {
        if (!class_exists($className) || !is_subclass_of($className, AbstractFacade::class)) {
            throw ModuleDoubleException::notAFacade($className);
        }
    }

    /**
     * Register everything a double needs from the configuration. The pillar swaps
     * and the resolved-class overrides come later, because a bootstrap resets them.
     *
     * A class or interface gets a binding, which the class resolver reads for a
     * pillar's constructor, and a lazy service, which `Container::get()` consults
     * first and which wins over a binding in `gacela.php`.
     *
     * A container id gets an extension, which replaces the service wherever
     * `gacela.php` registers it. Do not combine the two: the module's Provider
     * would overwrite the result. What a Provider registers is replaced in
     * {@see replaceInProviders()}.
     *
     * @param Closure(mixed, Container): mixed $extension
     */
    private static function registerDoubleIn(GacelaConfig $config, string $id, mixed $double, Closure $extension): void
    {
        if (!class_exists($id) && !interface_exists($id, false)) {
            $config->extendService($id, $extension);

            return;
        }

        /**
         * @var class-string $id
         * @var class-string|object $double
         */
        $config->addBinding($id, $double);
        $config->addLazy($id, self::doubleFactory($double));
    }

    /**
     * What a module's Provider registers, whether it builds the service itself,
     * sets a plain value, or sets null for a dependency that is optional.
     *
     * @param array<string, Closure(Container): mixed> $services
     */
    private static function replaceInProviders(Container $container, array $services): void
    {
        foreach ($services as $id => $service) {
            $container->replaceInScopes(Container::idOfKey($id), $service);
        }
    }

    /**
     * The double as the replacement of what a Provider registers, and as the
     * extension of what `gacela.php` registers. A module reads an id through both,
     * and the second keeps what the first has just built, so a closure is called
     * once for each service.
     *
     * A container ignores a null extension, so a double that turns out to be null
     * has to be reported.
     *
     * @return array{Closure(Container): mixed, Closure(mixed, Container): mixed}
     */
    private static function servicesFor(string $id, mixed $double): array
    {
        $factory = self::doubleFactory($double);
        /** @var WeakMap<Container, array{mixed}> $built */
        $built = new WeakMap();

        $build = static fn (Container $container): mixed => $factory($container) ?? throw ModuleDoubleException::isNull($id);

        return [
            static function (Container $container) use ($build, $built): mixed {
                /** @var mixed $service */
                $service = $build($container);
                $built[$container] = [$service];

                return $service;
            },
            static function (mixed $current, Container $container) use ($build, $built): mixed {
                $own = $built[$container] ?? null;

                return $own !== null && $own[0] === $current ? $current : $build($container);
            },
        ];
    }

    /**
     * The double as something the container can call for a value. A class-string is
     * resolved, as in `addBinding()`; any other value is the service itself.
     *
     * Only the exact class name counts: PHP finds a class in any letter case, and
     * the driver name `'pdo'` must stay a string.
     */
    private static function doubleFactory(mixed $double): Closure
    {
        if ($double instanceof Closure) {
            return $double;
        }

        if (is_string($double)
            && (class_exists($double) || interface_exists($double, false))
            && (new ReflectionClass($double))->getName() === ltrim($double, '\\')
        ) {
            return static fn (Container $container): mixed => $container->get($double);
        }

        return static fn (): mixed => $double;
    }

    /**
     * Apply the doubles that must be registered after the bootstrap, because it
     * resets the resolver's global instances.
     *
     * @param array<string, mixed> $doubles
     */
    private function applyResolvedClassDoubles(array $doubles): void
    {
        /** @var mixed $double */
        foreach ($doubles as $key => $double) {
            $id = Container::idOfKey($key);
            if (self::isPillarDouble($double)) {
                /** @var AbstractConfig|AbstractFactory|AbstractProvider $double */
                $this->swapModulePillarDouble($id, $double);
            } elseif (is_object($double) && !$double instanceof Closure) {
                // The Locator consults the resolver's global instances before the
                // container, for `getProvidedDependency()` and `#[ServiceMap]` alike.
                // A key that names no class is never looked up, so it does no harm.
                Gacela::overrideExistingResolvedClass($id, $double);
            }
        }
    }

    /**
     * Answer a class or interface double where a pillar constructor asks for it.
     *
     * A contextual binding is read before whatever `gacela.php` registers for the
     * type, and leaves every class outside this module's pillars alone. Written
     * after the bootstrap, which would discard it.
     *
     * @param class-string         $facadeClass
     * @param array<string, mixed> $doubles
     */
    private function scopeDoublesToPillarsOf(string $facadeClass, array $doubles): void
    {
        $pillars = [
            (new FactoryResolver())->findClassNameFor($facadeClass),
            (new ConfigResolver())->findClassNameFor($facadeClass),
            (new ProviderResolver())->findClassNameFor($facadeClass),
        ];

        $container = AbstractClassResolver::pillarContainer();

        /** @var mixed $double */
        foreach ($doubles as $key => $double) {
            $id = Container::idOfKey($key);
            if (self::isPillarDouble($double)) {
                continue;
            }

            if (!class_exists($id) && !interface_exists($id, false)) {
                continue;
            }

            foreach ($pillars as $pillar) {
                if ($pillar !== null) {
                    $container->when($pillar)->needs($id)->give($double);
                }
            }
        }
    }

    private static function isPillarDouble(mixed $double): bool
    {
        return $double instanceof AbstractFactory
            || $double instanceof AbstractConfig
            || $double instanceof AbstractProvider;
    }

    /**
     * Fail with the cause when nothing was recorded. Only {@see bootstrapGacela()}
     * registers the listener, so after a direct `Gacela::bootstrap()` every
     * assertion would say "was not resolved" about services that were.
     */
    private function assertGacelaEventsAreBeingRecorded(): void
    {
        $message = $this->applicationDisablesListeners()
            ? <<<'MESSAGE'
                No Gacela events were recorded, because the application calls disableEventListeners().
                Assert on something other than events, or leave that call out for this test.
                MESSAGE
            : <<<'MESSAGE'
                No Gacela events were recorded, so this assertion cannot answer anything.
                Bootstrap with $this->bootstrapGacela(...) instead of Gacela::bootstrap(...):
                it registers the listener these assertions read.
                MESSAGE;

        self::assertNotSame([], $this->recordedGacelaEvents, $message);
    }

    private function applicationDisablesListeners(): bool
    {
        try {
            $setup = Config::getInstance()->getSetupGacela();
        } catch (GacelaNotBootstrappedException) {
            return false;
        }

        return $setup instanceof SetupGacela && !$setup->areEventListenersEnabled();
    }

    /**
     * The distinct event classes recorded, in dispatch order, for the failure
     * message.
     */
    private function dispatchedClassList(): string
    {
        $classes = [];

        foreach ($this->recordedGacelaEvents as $event) {
            // Keyed by the name and holding it: the key is what makes the list
            // distinct, the value is what gets printed.
            $classes[$event::class] = $event::class;
        }

        return $classes === [] ? 'nothing' : implode(', ', $classes);
    }
}
