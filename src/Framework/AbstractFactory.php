<?php

declare(strict_types=1);

namespace Gacela\Framework;

use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\ClassResolver\ClassInfo;
use Gacela\Framework\ClassResolver\Provider\ProviderNotFoundException;
use Gacela\Framework\ClassResolver\Provider\ProviderResolver;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Container\Locator;
use Gacela\Framework\Container\UnprovidedDependency;
use Gacela\Framework\Event\Dispatcher\ApplicationEventDispatcher;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Event\Dispatcher\EventDispatcherProvider;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;
use Gacela\Framework\Event\Provider\ProviderRegisteredEvent;
use Gacela\Framework\Exception\PluginStackException;
use Gacela\Framework\Plugins\Membership\ListenerMember;
use Gacela\Framework\Plugins\PluginStack;
use LogicException;
use Throwable;

use function array_map;
use function is_callable;
use function sprintf;

/**
 * @template TConfig of AbstractConfig = AbstractConfig
 */
abstract class AbstractFactory
{
    /** @use ConfigResolverAwareTrait<TConfig> */
    use ConfigResolverAwareTrait;
    use EventDispatchingCapabilities;

    /** @var array<string,Container> */
    private static array $containers = [];

    /**
     * The application container, shared by every module. Each module gets a scope
     * of it, so `gacela.php` is applied once, and what a module registers shadows
     * the parent for that module alone.
     */
    private static ?Container $appContainer = null;

    /**
     * Modules that resolved no Provider. Their container still serves make(), but
     * getProvidedDependency() reports the missing Provider.
     *
     * @var array<string,bool>
     */
    private static array $providerless = [];

    /** @var array<string,mixed> */
    private array $instances = [];

    /**
     * Adopt the container the bootstrap already built. It is pushed in by
     * {@see Gacela::bootstrap()} because a Factory that calls `Gacela::container()`
     * would create a dependency cycle.
     *
     * @internal
     */
    public static function useAppContainer(Container $container): void
    {
        self::$appContainer = $container;
    }

    /**
     * @internal
     */
    public static function resetCache(): void
    {
        self::resetModuleContainers();
        self::$appContainer = null;
    }

    /**
     * Drops each module's container, and the services its Provider set there,
     * while the application container `gacela.php` configured is kept.
     *
     * @internal see {@see \Gacela\Framework\Gacela::resetRequestState()}
     */
    public static function resetModuleContainers(): void
    {
        self::$containers = [];
        self::$providerless = [];
    }

    /**
     * @template T
     *
     * @param callable():T $creator
     *
     * @return T
     */
    protected function singleton(string $key, callable $creator): mixed
    {
        /** @var T $instance */
        $instance = $this->instances[$key] ??= $creator();

        return $instance;
    }

    /**
     * The declared implementations of one interface, in order, typed. Not read
     * through `getProvidedDependency()`, where the same id means one registered
     * implementation.
     *
     * @template TPlugin of object
     *
     * @param class-string<TPlugin> $contract
     *
     * @return PluginStack<TPlugin>
     */
    protected function getPluginStack(string $contract): PluginStack
    {
        // Not through getProvidedDependency(): a stack is declared in gacela.php,
        // so a module that only reads it needs no Provider.
        $container = $this->getContainer();
        $ownId = Container::pluginStackId($contract);
        $stack = $container->get($container->provides($ownId) ? $ownId : $contract);

        if (!$stack instanceof PluginStack) {
            throw PluginStackException::notDeclared($contract, $this->attributePluginsOf($contract), Config::getInstance()->getAppRootDir());
        }

        /** @var PluginStack<TPlugin> $stack */
        return $stack;
    }

    protected function getProvidedDependency(string $key): mixed
    {
        $container = $this->getContainer();

        if (self::$providerless[static::class]) {
            throw new ProviderNotFoundException(static::class, $key, $container->provides($key));
        }

        /** @psalm-suppress MixedAssignment */
        $value = $container->get($key);

        if ($value === null) {
            UnprovidedDependency::report(static::class, $key, $container, Config::getInstance()->getAppRootDir());
        }

        return $value;
    }

    /**
     * Resolve a class through the module container with autowiring, honoring the
     * DI attributes (#[Inject], #[Singleton], #[Factory], #[Lazy]).
     *
     * Pass $params to override constructor arguments by name (top level only);
     * the instance is then always built fresh.
     *
     * @template T of object
     *
     * @param class-string<T> $className
     * @param array<string, mixed> $params
     *
     * @return T
     */
    protected function make(string $className, array $params = []): object
    {
        return $this->getContainer()->make($className, $params);
    }

    /**
     * Read only once the stack is known to be missing, so a declared stack never
     * pays for it. A scan that fails here must not replace the original message.
     *
     * @return list<string>
     */
    private function attributePluginsOf(string $contract): array
    {
        try {
            $plugins = Container::attributeMembers()->plugins;
        } catch (Throwable) {
            return [];
        }

        $classes = [];
        foreach ($plugins as $member) {
            if ($member->contract === $contract) {
                $classes[] = $member->plugin;
            }
        }

        return $classes;
    }

    private function getContainer(): Container
    {
        $containerKey = static::class;

        if (!isset(self::$containers[$containerKey])) {
            self::$containers[$containerKey] = $this->createContainerWithProvidedDependencies();
        }

        return self::$containers[$containerKey];
    }

    private function createContainerWithProvidedDependencies(): Container
    {
        $container = $this->appContainer()->createScope();
        $this->provideEventDispatcher($container);
        $this->scheduleAppWideExtensions($container);

        $resolver = (new ProviderResolver())->resolve($this);

        if ($resolver !== null) {
            // After resolving the Provider, which names the extensions, and before
            // running it: storing the id is what applies the queued extension.
            $this->scheduleExtensionsFor($resolver::class, $container);
        }

        $resolver?->register($container);

        if ($resolver !== null) {
            $this->notifyProviderRegistered($resolver::class);
        }

        // make() works without a Provider; getProvidedDependency() reports it
        // missing.
        self::$providerless[static::class] = $resolver === null;

        return $container;
    }

    /**
     * Provide the event dispatcher to the module, so a Factory can dispatch its own
     * events through `getProvidedDependency(EventDispatcherInterface::class)`.
     *
     * Registered on the module scope, because `debug:container` and
     * `validate:config` report the application container, which should only hold
     * what the project registered. An application or Provider that registers the id
     * wins. Resolved on every `get()`, so a dispatcher replaced later is seen.
     */
    private function provideEventDispatcher(Container $scope): void
    {
        if ($scope->provides(EventDispatcherInterface::class)) {
            return;
        }

        $scope->set(
            EventDispatcherInterface::class,
            $scope->factory(fn (): EventDispatcherInterface => $this->withAttributeListeners(EventDispatcherProvider::get())),
        );
    }

    /**
     * Unless `disableEventListeners()` turned listening off. The listener class is
     * resolved on each event from the application container, so a module double
     * replaces it and `Gacela::resetRequestState()` drops it.
     */
    private function withAttributeListeners(EventDispatcherInterface $dispatcher): EventDispatcherInterface
    {
        $appContainer = $this->appContainer();

        $setup = Config::getInstance()->getSetupGacela();
        if ($setup instanceof SetupGacela && !$setup->areEventListenersEnabled()) {
            return $dispatcher;
        }

        return new ApplicationEventDispatcher($dispatcher, static fn (): array => array_map(
            static fn (ListenerMember $member): array => [
                $member->event,
                static function (object $event) use ($member, $appContainer): void {
                    $listener = [Locator::getRequiredSingleton($member->class, $appContainer), $member->method];
                    if (!is_callable($listener)) {
                        throw new LogicException(sprintf('%s::%s() is listed as an #[AsListener] and is no public method: after renaming one, run `vendor/bin/gacela cache:clear`', $member->class, $member->method));
                    }

                    $listener($event);
                },
            ],
            Container::attributeListeners(),
        ));
    }

    /**
     * Apply `extendService()` to what this module's Provider registers, which an
     * extension held by the parent cannot reach. An id the parent owns is skipped:
     * the parent extends it, and a scope may not extend an inherited instance.
     */
    private function scheduleAppWideExtensions(Container $scope): void
    {
        $parent = $this->appContainer();

        foreach (Config::getInstance()->getSetupGacela()->getServicesToExtend() as $key => $extensions) {
            $id = Container::idOfKey($key);
            if ($parent->provides($id)) {
                continue;
            }

            foreach ($extensions as $extension) {
                $scope->extend($id, $extension);
            }
        }
    }

    /**
     * Schedule the extensions declared for this module's Provider with
     * `extendProviderService()`.
     *
     * @param class-string $providerClass
     */
    private function scheduleExtensionsFor(string $providerClass, Container $scope): void
    {
        $byId = Config::getInstance()->getSetupGacela()->getProviderServicesToExtend()[$providerClass] ?? [];

        foreach ($byId as $key => $extensions) {
            $id = Container::idOfKey($key);
            $isInherited = $this->appContainer()->provides($id);

            foreach ($extensions as $extension) {
                if ($isInherited) {
                    $scope->extendOwn($id, $extension);
                } else {
                    $scope->extend($id, $extension);
                }
            }
        }
    }

    /**
     * Built on first use, so a process that never touches a Factory does not pay
     * for it.
     */
    private function appContainer(): Container
    {
        if (self::$appContainer instanceof Container) {
            return self::$appContainer;
        }

        // Only reached when nothing bootstrapped: `Gacela::bootstrap()` passes its
        // container through useAppContainer().
        return self::$appContainer = Container::withConfig(Config::getInstance());
    }

    private function notifyProviderRegistered(string $providerClass): void
    {
        if (self::shouldDispatch(ProviderRegisteredEvent::class)) {
            self::dispatchEvent(new ProviderRegisteredEvent(
                $providerClass,
                ClassInfo::from($this)->getModuleName(),
            ));
        }
    }
}
