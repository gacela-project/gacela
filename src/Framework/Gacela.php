<?php

declare(strict_types=1);

namespace Gacela\Framework;

use Closure;
use Composer\InstalledVersions;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Bootstrap\Package\PackageContribution;
use Gacela\Framework\Bootstrap\Package\PackageDiscoveryRegistry;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Bootstrap\SetupGacelaInterface;
use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\Cache\WritableDirectory;
use Gacela\Framework\ClassResolver\AbstractClassResolver;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;
use Gacela\Framework\ClassResolver\Cache\GacelaFileCache;
use Gacela\Framework\ClassResolver\Cache\InMemoryCache;
use Gacela\Framework\ClassResolver\ClassInfo;
use Gacela\Framework\ClassResolver\ClassNameFinder\ClassValidator;
use Gacela\Framework\ClassResolver\ClassResolverCache;
use Gacela\Framework\ClassResolver\GlobalInstance\AnonymousGlobal;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Config\ConfigFactory;
use Gacela\Framework\Config\PathFinder;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Container\Locator;
use Gacela\Framework\Container\SharedPlanCache;
use Gacela\Framework\Event\Bootstrap\GacelaBootstrapFinishedEvent;
use Gacela\Framework\Event\Bootstrap\GacelaBootstrapStartedEvent;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;
use Gacela\Framework\Exception\GacelaNotBootstrappedException;
use Gacela\Framework\Exception\PluginException;
use Gacela\Framework\Exception\ServiceNotFoundException;
use Gacela\Framework\Health\HealthCheckRegistry;
use Gacela\Framework\Plugins\Membership\AttributeMembership;
use Gacela\Framework\ServiceResolver\DocBlockResolver;
use Gacela\Framework\ServiceResolver\ServiceResolverCache;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;

use function class_exists;
use function is_a;
use function is_callable;
use function is_object;
use function is_string;

final class Gacela
{
    use EventDispatchingCapabilities;

    private const PACKAGE_NAME = 'gacela-project/gacela';

    private static ?Container $mainContainer = null;

    private static ?string $appRootDir = null;

    /**
     * The installed version of gacela, derived at runtime from Composer's
     * metadata so it never drifts from the actual release being shipped.
     */
    public static function version(): string
    {
        if (!InstalledVersions::isInstalled(self::PACKAGE_NAME)) {
            return 'unknown';
        }

        return InstalledVersions::getPrettyVersion(self::PACKAGE_NAME) ?? 'unknown';
    }

    /**
     * Define the entry point of Gacela.
     *
     * @param  null|Closure(GacelaConfig):void  $configFn
     */
    public static function bootstrap(string $appRootDir, ?Closure $configFn = null): void
    {
        $startTime = hrtime(true);

        $appRootDir = self::normalizeRootDir($appRootDir);
        self::$appRootDir = $appRootDir;

        self::$mainContainer = null;
        Locator::resetInstance();

        // Before the config files are read, so checks registered in gacela.php and
        // gacela-{env}.php add up within one bootstrap.
        HealthCheckRegistry::reset();

        // The config files are read again below, so the ones added since an
        // earlier bootstrap have to be found.
        PathFinder::resetCache();

        $setup = self::processConfigFnIntoSetup($configFn);
        $resetFirst = $setup->shouldResetInMemoryCache();

        if ($resetFirst) {
            self::resetCache();
        }

        $config = self::createConfig($setup, $appRootDir);

        if (!$resetFirst && $config->getFactory()->projectAsksForAReset()) {
            // Read once: the config keeps what `gacela.php` declared.
            self::resetCache();
            Config::useInstance($config);
        } elseif (!$resetFirst && self::assemblesAReset($config)) {
            // A package or `gacela-{env}.php` asked for the reset during the
            // merge, when the caches are already in use. Reset, then build again
            // from the same closure.
            self::resetCache();
            HealthCheckRegistry::reset();
            $config = self::createConfig(self::processConfigFnIntoSetup($configFn), $appRootDir);
        }

        // Before init(): the containers it builds take the shared plan cache,
        // so it has to hold what earlier processes planned by then.
        self::persistContainerPlans($config);

        $config->getFactory()->announceDiscoveredPackages();

        if (self::shouldDispatch(GacelaBootstrapStartedEvent::class)) {
            self::dispatchEvent(new GacelaBootstrapStartedEvent($appRootDir));
        }

        // Batch the file-cache writes of this bootstrap into one atomic write per
        // cache file, instead of one full rewrite per newly found key.
        AbstractPhpFileCache::beginBatch();

        try {
            $config->init();
            self::runPlugins($config);
        } finally {
            AbstractPhpFileCache::commitBatch();
        }

        if (self::shouldDispatch(GacelaBootstrapFinishedEvent::class)) {
            self::dispatchEvent(new GacelaBootstrapFinishedEvent((float)(hrtime(true) - $startTime) / 1e6));
        }
    }

    /**
     * Cache one instance per id, including factory services, until resetRequestState() clears the Locator.
     *
     * @template T
     *
     * @param  class-string<T>  $className
     *
     * @return T|null
     */
    public static function get(string $className): mixed
    {
        return Locator::getSingleton($className, self::container());
    }

    /**
     * Get a service from the container, throwing an exception if not found.
     * Use this when you expect the service to exist and want type-safe returns.
     *
     * @template T of object
     *
     * @param  class-string<T>  $className
     *
     * @throws ServiceNotFoundException
     *
     * @return T
     */
    public static function getRequired(string $className): object
    {
        return Locator::getRequiredSingleton($className, self::container());
    }

    /**
     * Get the main dependency injection container.
     * This is the actual container created during bootstrap with all runtime bindings and frozen services.
     *
     * @throws GacelaNotBootstrappedException if Gacela has not been bootstrapped yet
     */
    public static function container(): Container
    {
        if (!self::$mainContainer instanceof Container) {
            throw new GacelaNotBootstrappedException();
        }

        return self::$mainContainer;
    }

    /**
     * Get the application root dir set when bootstrapping gacela
     */
    public static function rootDir(): string
    {
        if (self::$appRootDir === null) {
            throw new GacelaNotBootstrappedException();
        }

        return self::$appRootDir;
    }

    /**
     * Add an anonymous class as 'Config', 'Factory' or 'Provider' as a global resource
     * bound to the context that it is passed as second argument.
     *
     * @param  object|string  $context  It can be the string-key (file path) or the class/object itself.
     *                               If empty then the caller's file will be use
     */
    public static function addGlobal(object $resolvedClass, object|string $context = ''): void
    {
        if (is_object($context) || class_exists($context)) {
            $context = (new ReflectionClass($context))->getFileName() ?: $context;
        }

        if (is_string($context) && is_file($context)) {
            $context = ClassInfo::contextFromFile($context);
        } elseif ($context === '') {
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $callerFile = $trace[0]['file'] ?? __FILE__;
            $context = ClassInfo::contextFromFile($callerFile);
        }

        AnonymousGlobal::addGlobal($context, $resolvedClass);
    }

    public static function overrideExistingResolvedClass(string $className, object $resolvedClass): void
    {
        AnonymousGlobal::overrideExistingResolvedClass($className, $resolvedClass);
    }

    /**
     * Drop what a request can leave behind in a long-running process (FrankenPHP
     * worker mode, Laravel Octane, RoadRunner, Swoole): the Factories and every
     * `singleton()` they built, each module's container, the resolved pillars and
     * what `Gacela::get()` handed out.
     *
     * Everything derived from code and configuration is kept. A singleton declared
     * in `gacela.php` lives for the whole process, so bind anything request-bound
     * in a Provider instead.
     */
    public static function resetRequestState(): void
    {
        AbstractFacade::resetFactories();
        AbstractFactory::resetModuleContainers();
        AbstractClassResolver::resetInstances();
        Locator::resetInstance();
    }

    /**
     * Reset every singleton and in-memory cache registered by Gacela.
     *
     * `$appRootDir` and `$mainContainer` survive on purpose: bootstrap() sets the
     * root before it calls this, and Config::getInstance() reports "not
     * bootstrapped" afterwards.
     */
    public static function resetCache(): void
    {
        AnonymousGlobal::resetCache();

        AbstractFacade::resetCache();
        AbstractFactory::resetCache();
        AbstractClassResolver::resetCache();
        InMemoryCache::resetCache();
        GacelaFileCache::resetCache();
        AbstractPhpFileCache::resetCache();
        WritableDirectory::resetCache();
        FileCache::resetWriteFailures();
        ServiceResolverCache::resetCache();
        DocBlockResolver::resetCache();
        ClassResolverCache::resetCache();
        ConfigFactory::resetCache();
        // The registry describes the configuration that memo held.
        PackageDiscoveryRegistry::reset();
        // Not constant either: see PackageContribution::resetCache().
        PackageContribution::resetCache();
        PathFinder::resetCache();
        AttributeMembership::resetCache();
        ClassValidator::resetCache();
        // Not Container::resetStaticCaches(): that drops reflection output that
        // never goes stale and is slow to rebuild. cache:clear calls it.
        SharedPlanCache::resetCache();
        // Resets EventDispatcherProvider too.
        Config::resetInstance();
        Locator::resetInstance();
    }

    private static function persistContainerPlans(Config $config): void
    {
        // With resetInMemoryCache() in the closure, gacela.php is not merged
        // yet: its file-cache switch and directory would be read too early,
        // and the directory memoized for every cache after this one.
        $config->getFactory()->createGacelaFileConfig();

        if (!$config->getSetupGacela()->isFileCacheEnabled()) {
            return;
        }

        $cacheDir = $config->getCacheDir();
        if (!WritableDirectory::isUsable($cacheDir)) {
            return;
        }

        $file = AbstractPhpFileCache::absoluteFilename($cacheDir, SharedPlanCache::FILENAME, $config->getAppRootDir());
        if (is_file($file) && !FileCache::isSafeToRead($file)) {
            return;
        }

        SharedPlanCache::persistIn($file);
    }

    private static function normalizeRootDir(string $root): string
    {
        $trimmed = rtrim($root, '/\\');

        return $trimmed === '' || preg_match('/^[A-Za-z]:$/', $trimmed) === 1 ? $root : $trimmed;
    }

    private static function createConfig(SetupGacelaInterface $setup, string $appRootDir): Config
    {
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir($appRootDir);

        return $config;
    }

    private static function assemblesAReset(Config $config): bool
    {
        $config->getFactory()->createGacelaFileConfig();

        return $config->getSetupGacela()->shouldResetInMemoryCache();
    }

    /**
     * Without a closure the base is empty. `gacela.php` must not be the base,
     * because packages would then be merged after it and override the project;
     * {@see ConfigFactory} merges it after them.
     *
     * @param  null|Closure(GacelaConfig):void  $configFn
     */
    private static function processConfigFnIntoSetup(?Closure $configFn = null): SetupGacelaInterface
    {
        return $configFn instanceof Closure
            ? SetupGacela::fromCallable($configFn)
            : new SetupGacela();
    }

    private static function runPlugins(Config $config): void
    {
        self::$mainContainer = Container::withConfig($config);
        AbstractFactory::useAppContainer(self::$mainContainer);

        $plugins = $config->getSetupGacela()->getPlugins();

        foreach ($plugins as $plugin) {
            $current = self::resolvePlugin($plugin, self::$mainContainer);

            self::$mainContainer->resolve(
                $current,
                self::containerArguments(new ReflectionFunction($current), self::$mainContainer),
            );
        }
    }

    private static function resolvePlugin(string|callable $plugin, Container $container): Closure
    {
        if (is_callable($plugin)) {
            return Closure::fromCallable($plugin);
        }

        $current = self::instantiatePlugin($plugin, $container);
        if (!is_callable($current)) {
            throw PluginException::notCallable($plugin);
        }

        return Closure::fromCallable($current);
    }

    /**
     * Pass the application container: autowiring would build a fresh, empty one for
     * a parameter typed as a container.
     */
    private static function instantiatePlugin(string $plugin, Container $container): mixed
    {
        if (!class_exists($plugin)) {
            return $container->get($plugin);
        }

        $constructor = (new ReflectionClass($plugin))->getConstructor();
        $arguments = $constructor instanceof ReflectionMethod ? self::containerArguments($constructor, $container) : [];

        return $arguments === [] ? $container->get($plugin) : $container->make($plugin, $arguments);
    }

    /**
     * @return array<string, Container>
     */
    private static function containerArguments(ReflectionFunctionAbstract $function, Container $container): array
    {
        $arguments = [];

        foreach ($function->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && is_a($container, $type->getName())) {
                $arguments[$parameter->getName()] = $container;
            }
        }

        return $arguments;
    }
}
