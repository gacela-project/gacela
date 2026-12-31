<?php

declare(strict_types=1);

namespace Gacela\Framework\Testing;

use FilesystemIterator;
use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFacade;
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\ClassResolver\AbstractClassResolver;
use Gacela\Framework\ClassResolver\Cache\InMemoryCache;
use Gacela\Framework\ClassResolver\GlobalInstance\AnonymousGlobal;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Gacela;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use SplFileInfo;

use function class_exists;
use function is_array;
use function is_dir;
use function is_string;
use function is_subclass_of;
use function register_shutdown_function;
use function sprintf;

/**
 * PHPUnit trait that resets Gacela's container, config and in-memory caches
 * between test methods.
 *
 * ```php
 * use Gacela\Framework\Testing\ContainerFixture;
 * use PHPUnit\Framework\Attributes\Before;
 * use PHPUnit\Framework\TestCase;
 *
 * final class MyTest extends TestCase
 * {
 *     use ContainerFixture;
 *
 *     #[Before]
 *     protected function setUpContainer(): void
 *     {
 *         $this->resetContainer();
 *     }
 *
 *     public function test_it_works(): void
 *     {
 *         // Gacela state is guaranteed fresh here.
 *     }
 * }
 * ```
 *
 * {@see captureContainerState()} and {@see restoreContainerState()} swap state
 * in and out, and {@see containerTempDir()} creates a scratch directory that is
 * removed on its own.
 */
trait ContainerFixture
{
    /** @var list<string> */
    private array $containerTempDirs = [];

    private bool $containerTempDirsCleanupRegistered = false;

    /**
     * Reset every Gacela singleton and in-memory cache.
     */
    protected function resetContainer(): void
    {
        Gacela::resetCache();
    }

    /**
     * Alias for {@see resetContainer()}.
     */
    protected function resetGacelaSingletons(): void
    {
        $this->resetContainer();
    }

    /**
     * Resolve another module's Factory to a double, for as long as this test runs.
     *
     * ```php
     * $this->swapModuleFactory(BlogFacade::class, new class() extends BlogFactory {
     *     public function createPostReader(): PostReader { ... }
     * });
     * ```
     *
     * The swap is dropped by {@see resetContainer()}, which `GacelaTestCase`
     * already runs in `tearDown()`.
     *
     * @param class-string<AbstractFacade> $facadeClass the module to replace, named
     *                                                  by the class its consumers use
     */
    protected function swapModuleFactory(string $facadeClass, AbstractFactory $double): void
    {
        $this->swapModulePillar($facadeClass, 'Factory', $double);
    }

    /**
     * @see swapModuleFactory() for how the swap works and when it is dropped
     *
     * @param class-string<AbstractFacade> $facadeClass
     */
    protected function swapModuleConfig(string $facadeClass, AbstractConfig $double): void
    {
        $this->swapModulePillar($facadeClass, 'Config', $double);
    }

    /**
     * @see swapModuleFactory() for how the swap works and when it is dropped
     *
     * @param class-string<AbstractFacade> $facadeClass
     */
    protected function swapModuleProvider(string $facadeClass, AbstractProvider $double): void
    {
        $this->swapModulePillar($facadeClass, 'Provider', $double);
    }

    /**
     * Capture the in-memory class-name cache, the config values, the application
     * root and the cache directory. Resolved service instances are left out,
     * because they may hold resources that cannot be serialized.
     */
    protected function captureContainerState(): ContainerSnapshot
    {
        /** @var mixed $config */
        $config = self::readStaticProperty(Config::class, 'instance');

        $configValues = [];
        $appRootDir = null;
        $cacheDir = null;

        if ($config instanceof Config) {
            /** @var mixed $rawConfigValues */
            $rawConfigValues = self::readPrivateProperty($config, 'config');
            /** @var array<string, mixed> $configValues */
            $configValues = is_array($rawConfigValues) ? $rawConfigValues : [];

            /** @var mixed $rawAppRootDir */
            $rawAppRootDir = self::readPrivateProperty($config, 'appRootDir');
            $appRootDir = is_string($rawAppRootDir) ? $rawAppRootDir : null;

            /** @var mixed $rawCacheDir */
            $rawCacheDir = self::readPrivateProperty($config, 'cacheDir');
            $cacheDir = is_string($rawCacheDir) ? $rawCacheDir : null;
        }

        return new ContainerSnapshot(
            inMemoryCache: InMemoryCache::all(),
            config: $configValues,
            appRootDir: $appRootDir,
            cacheDir: $cacheDir,
        );
    }

    /**
     * Reset the current singletons, then apply the captured state. It does not
     * bootstrap again, so derived caches (e.g. ServiceResolverCache) stay empty and
     * are rebuilt lazily.
     */
    protected function restoreContainerState(ContainerSnapshot $snapshot): void
    {
        $this->resetContainer();

        foreach ($snapshot->inMemoryCache() as $key => $entries) {
            $cache = new InMemoryCache($key);
            foreach ($entries as $cacheKey => $className) {
                $cache->put($cacheKey, $className);
            }
        }

        $this->restoreConfigState($snapshot);
    }

    /**
     * Create and return a new temporary directory. Every call returns a different
     * one, removed when the PHP process ends.
     */
    protected function containerTempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'gacela-container-fixture-' . bin2hex(random_bytes(8));

        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Failed to create temp dir: %s', $dir));
        }

        $this->containerTempDirs[] = $dir;
        $this->registerContainerTempDirsCleanup();

        return $dir;
    }

    /**
     * Remove the directories created via {@see containerTempDir()}. Runs at
     * shutdown, and can be a PHPUnit `#[After]` hook to clean up between methods.
     */
    protected function cleanupContainerTempDirs(): void
    {
        foreach ($this->containerTempDirs as $dir) {
            self::removeDirectoryRecursively($dir);
        }

        $this->containerTempDirs = [];
    }

    /**
     * Uses a fresh `SetupGacela`: the active one holds closures, and a snapshot
     * only holds data that survives serialization.
     */
    private function restoreConfigState(ContainerSnapshot $snapshot): void
    {
        $appRootDir = $snapshot->appRootDir();
        $cacheDir = $snapshot->cacheDir();

        if ($appRootDir === null && $cacheDir === null && $snapshot->config() === []) {
            // Captured before Gacela was bootstrapped: there is nothing to restore.
            return;
        }

        $config = Config::createWithSetup(new SetupGacela());

        self::writePrivateProperty($config, 'config', $snapshot->config());
        // init() re-reads the config files and would overwrite what was just
        // restored, and get() runs it whenever this flag is false.
        self::writePrivateProperty($config, 'initialized', true);

        if ($appRootDir !== null) {
            $config->setAppRootDir($appRootDir);
            self::writeStaticProperty(Gacela::class, 'appRootDir', $appRootDir);
        }

        if ($cacheDir !== null) {
            self::writePrivateProperty($config, 'cacheDir', $cacheDir);
        }
    }

    /**
     * Register the double under the key the resolver derives from the module's
     * namespace and the pillar type, whatever the module's own class is named.
     *
     * @param class-string<AbstractFacade> $facadeClass
     */
    private function swapModulePillar(string $facadeClass, string $resolvableType, object $double): void
    {
        if (!class_exists($facadeClass) || !is_subclass_of($facadeClass, AbstractFacade::class)) {
            throw ModuleDoubleException::notAFacade($facadeClass);
        }

        $namespace = (new ReflectionClass($facadeClass))->getNamespaceName();
        AnonymousGlobal::overrideExistingResolvedClass($namespace . '\\' . $resolvableType, $double);

        // A Facade holds its Factory in a static, a Factory holds its Config and
        // container, and the resolver holds the Factory. Without clearing them the
        // swap has no effect. The application container stays, because the test
        // has registered its doubles there.
        AbstractFacade::resetCache();
        AbstractFactory::resetModuleContainers();
        AbstractClassResolver::resetInstances();
    }

    private function registerContainerTempDirsCleanup(): void
    {
        if ($this->containerTempDirsCleanupRegistered) {
            return;
        }

        $this->containerTempDirsCleanupRegistered = true;

        register_shutdown_function(function (): void {
            $this->cleanupContainerTempDirs();
        });
    }

    private static function removeDirectoryRecursively(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private static function readPrivateProperty(object $object, string $property): mixed
    {
        return self::propertyOf($object, $property)?->getValue($object);
    }

    /**
     * @param  class-string  $className
     */
    private static function readStaticProperty(string $className, string $property): mixed
    {
        return self::propertyOf($className, $property)?->getValue();
    }

    private static function writePrivateProperty(object $object, string $property, mixed $value): void
    {
        self::propertyOf($object, $property)?->setValue($object, $value);
    }

    /**
     * @param  class-string  $className
     */
    private static function writeStaticProperty(string $className, string $property, mixed $value): void
    {
        self::propertyOf($className, $property)?->setValue(null, $value);
    }

    /**
     * Null when the property is absent: a renamed private field must not break the
     * test suites that use this trait.
     *
     * @param  class-string|object  $target
     */
    private static function propertyOf(string|object $target, string $property): ?ReflectionProperty
    {
        $reflection = new ReflectionClass($target);

        return $reflection->hasProperty($property)
            ? $reflection->getProperty($property)
            : null;
    }
}
