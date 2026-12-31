<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use Closure;
use Gacela\Framework\Bootstrap\Package\InstalledPackagesReader;
use Gacela\Framework\Bootstrap\Package\PackageDiscovery;
use Gacela\Framework\Bootstrap\Package\PackageDiscoveryRegistry;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Bootstrap\SetupGacelaInterface;
use Gacela\Framework\ClassResolver\ClassInfo;
use Gacela\Framework\ClassResolver\GlobalKey;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use Gacela\Framework\Config\GacelaFileConfig\Factory\GacelaConfigFromBootstrapFactory;
use Gacela\Framework\Config\GacelaFileConfig\Factory\GacelaConfigUsingGacelaPhpFileFactory;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Config\PathNormalizer\AbsolutePathNormalizer;
use Gacela\Framework\Config\PathNormalizer\WithoutSuffixAbsolutePathStrategy;
use Gacela\Framework\Config\PathNormalizer\WithSuffixAbsolutePathStrategy;
use Gacela\Framework\Event\Bootstrap\PackageConfigMergedEvent;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;

use function array_slice;
use function count;
use function sprintf;

/**
 * Assembles the configuration during bootstrap, before any module exists.
 *
 * Not an AbstractFactory: that base needs the container and the resolvers,
 * which are not available this early.
 */
final class ConfigFactory
{
    use EventDispatchingCapabilities;

    private const GACELA_PHP_CONFIG_FILENAME = 'gacela';

    private const GACELA_PHP_CONFIG_EXTENSION = '.php';

    private static ?GacelaConfigFileInterface $gacelaFileConfig = null;

    /**
     * What the memo above was built from. A second `Gacela::bootstrap()` in one
     * process builds a new setup and must not get the first one's merged config.
     * The instance is kept because `spl_object_id()` values are reused.
     */
    private static ?SetupGacelaInterface $memoizedSetup = null;

    private static ?string $memoizedAppRootDir = null;

    private ?PackageDiscovery $packageDiscovery = null;

    /** False when there is no project file left to read. */
    private GacelaConfigUsingGacelaPhpFileFactory|false|null $projectFile = null;

    /**
     * @param ?Closure(): string $cacheDirProvider where to remember the resolved
     *                                             list of package config files, or
     *                                             null to read it on every boot
     */
    public function __construct(
        private readonly string $appRootDir,
        private readonly SetupGacelaInterface $setup,
        private readonly ?Closure $cacheDirProvider = null,
    ) {
    }

    public static function resetCache(): void
    {
        self::$gacelaFileConfig = null;
        self::$memoizedSetup = null;
        self::$memoizedAppRootDir = null;
    }

    public function createConfigLoader(): ConfigLoader
    {
        return new ConfigLoader(
            $this->createGacelaFileConfig(),
            $this->createPathFinder(),
            $this->createPathNormalizer(),
        );
    }

    public function createGacelaFileConfig(): GacelaConfigFileInterface
    {
        $memoized = $this->memoized();
        if ($memoized instanceof GacelaConfigFileInterface) {
            return $memoized;
        }

        $fileIo = $this->createFileIo();

        $projectFactory = $this->projectFile($fileIo) ?: null;

        // Read before the packages are discovered, because this file says which
        // packages the project refuses. Memoized, so it is still read once.
        $projectSetup = $projectFactory?->createSetup();
        $gacelaPhpPath = $this->getGacelaPhpPathFromEnv();
        $envFactory = $fileIo->existsFile($gacelaPhpPath)
            ? new GacelaConfigUsingGacelaPhpFileFactory($gacelaPhpPath, $this->setup, $fileIo)
            : null;
        $this->mergeFileCacheSettings($projectSetup);
        // A package may read a service the project hands over, and it runs
        // before the project's file is merged.
        $this->mergeExternalServices($projectSetup);

        // First, so the project has the last word: the fold below lets a later
        // source win, and so does the setup merge each of these performs.
        $namespacesOfProject = $this->setup->getProjectNamespaces();
        $gacelaConfigFiles = $this->discoverPackages($fileIo, $projectSetup, $envFactory instanceof GacelaConfigUsingGacelaPhpFileFactory);
        $namespacesOfPackages = $this->takeNamespacesBehind(count($namespacesOfProject));

        if ($projectFactory instanceof GacelaConfigUsingGacelaPhpFileFactory) {
            $gacelaConfigFiles[] = $projectFactory->createGacelaFileConfig();
        }

        if ($envFactory instanceof GacelaConfigUsingGacelaPhpFileFactory) {
            $gacelaConfigFiles[] = $envFactory->createGacelaFileConfig();
        }

        $this->mergeProjectNamespaces($namespacesOfPackages);

        $this->packageDiscovery?->persistDeferredCache($this->packageCacheDirProvider());

        $merged = array_reduce(
            $gacelaConfigFiles,
            static fn (GacelaConfigFileInterface $carry, GacelaConfigFileInterface $item): GacelaConfigFileInterface => $carry->merge($item),
            (new GacelaConfigFromBootstrapFactory($this->setup))->createGacelaFileConfig(),
        );

        // Checked on the merged file: two sources can each declare the same
        // suffix for a different kind and both pass their own builder's check.
        $suffixTypes = $merged->getSuffixTypes();
        ResolvableTypes::assertUnambiguous($suffixTypes);

        if (ResolvableTypes::syncFrom($suffixTypes)) {
            // Both memos hold answers about which suffix names which kind.
            GlobalKey::resetCache();
            ClassInfo::resetCache();
        }

        return $this->memoize($merged);
    }

    /**
     * The dimensions this project declared, resolved from the environment.
     *
     * @internal
     */
    public function dimensions(): ConfigDimensions
    {
        return ConfigDimensions::fromEnvironment($this->setup->getConfigDimensions());
    }

    /**
     * Answers before any package runs and before anything is merged, so the
     * bootstrap can reset first and build the configuration once.
     *
     * @internal
     */
    public function projectAsksForAReset(): bool
    {
        $projectFile = $this->projectFile($this->createFileIo());

        return $projectFile instanceof GacelaConfigUsingGacelaPhpFileFactory
            && $projectFile->createSetup()?->shouldResetInMemoryCache() === true;
    }

    /**
     * One event per discovered package, in merge order. Called after the merge, so
     * that a listener registered in `gacela.php` receives them.
     *
     * @internal
     */
    public function announceDiscoveredPackages(): void
    {
        if (!self::shouldDispatch(PackageConfigMergedEvent::class)) {
            return;
        }

        foreach (PackageDiscoveryRegistry::discovered() as $package) {
            self::dispatchEvent(new PackageConfigMergedEvent(
                $package->name,
                $package->configFile,
                $package->position,
            ));
        }
    }

    /**
     * The configuration every installed package declared, merged before the
     * project's own.
     *
     * The opt-out is read from the bootstrap closure and from `gacela.php`. An
     * environment file is merged too late for it, and `doctor` reports that.
     *
     * @return list<GacelaConfigFileInterface>
     */
    private function discoverPackages(FileIoInterface $fileIo, ?SetupGacela $projectSetup, bool $deferCache): array
    {
        // Most applications have nothing to discover, so check for the manifest
        // before building anything. This runs on every bootstrap.
        if (!$fileIo->existsFile((new InstalledPackagesReader($this->appRootDir))->path())) {
            PackageDiscoveryRegistry::reset();

            return [];
        }

        $fromBootstrap = $this->setup instanceof SetupGacela ? $this->setup->getDontDiscover() : [];

        $this->packageDiscovery = new PackageDiscovery(
            $this->appRootDir,
            $this->setup,
            $fileIo,
            $this->packageCacheDirProvider(),
        );

        return $this->packageDiscovery->discover([
            ...$fromBootstrap,
            ...($projectSetup?->getDontDiscover() ?? []),
        ], $deferCache);
    }

    private function projectFile(FileIoInterface $fileIo): GacelaConfigUsingGacelaPhpFileFactory|false
    {
        if ($this->projectFile !== null) {
            return $this->projectFile;
        }

        $path = $this->getGacelaPhpDefaultPath();

        // With `SetupGacela::fromFile()` the base already holds everything this
        // file declares. Merging it again would add each config item twice and
        // run each plugin twice.
        $alreadyInTheBase = $this->setup instanceof SetupGacela && $this->setup->wasBuiltFrom($path);

        return $this->projectFile = !$alreadyInTheBase && $fileIo->existsFile($path)
            ? new GacelaConfigUsingGacelaPhpFileFactory($path, $this->setup, $fileIo)
            : false;
    }

    private function mergeExternalServices(?SetupGacela $projectSetup): void
    {
        $services = $projectSetup?->externalServices() ?? [];
        if ($services !== [] && $this->setup instanceof SetupGacela) {
            $this->setup->mergeExternalServices($services);
        }
    }

    /**
     * Unlike the rest of the merge, the first namespace that has a class wins.
     * What the packages added is taken out here and goes behind the project's.
     *
     * @return list<string>
     */
    private function takeNamespacesBehind(int $position): array
    {
        $namespaces = $this->setup->getProjectNamespaces();
        $taken = array_slice($namespaces, $position);
        if ($taken !== [] && $this->setup instanceof SetupGacela) {
            $this->setup->setProjectNamespaces(array_slice($namespaces, 0, $position));
        }

        return $taken;
    }

    /**
     * @param list<string> $namespaces
     */
    private function mergeProjectNamespaces(array $namespaces): void
    {
        if ($namespaces !== [] && $this->setup instanceof SetupGacela) {
            $this->setup->mergeProjectNamespaces($namespaces);
        }
    }

    private function mergeFileCacheSettings(?SetupGacela $fileSetup): void
    {
        if ($this->setup instanceof SetupGacela && $fileSetup instanceof SetupGacela) {
            $this->setup->mergeFileCacheSettings($fileSetup);
        }
    }

    /**
     * Null when the file cache is off: every boot then reads `installed.json`
     * again.
     *
     * @return ?Closure(): string
     */
    private function packageCacheDirProvider(): ?Closure
    {
        return $this->setup->isFileCacheEnabled() ? $this->cacheDirProvider : null;
    }

    /**
     * The memo, but only when it belongs to this factory's app root and setup.
     */
    private function memoized(): ?GacelaConfigFileInterface
    {
        if (self::$memoizedAppRootDir !== $this->appRootDir || self::$memoizedSetup !== $this->setup) {
            return null;
        }

        return self::$gacelaFileConfig;
    }

    private function memoize(GacelaConfigFileInterface $gacelaFileConfig): GacelaConfigFileInterface
    {
        self::$gacelaFileConfig = $gacelaFileConfig;
        self::$memoizedSetup = $this->setup;
        self::$memoizedAppRootDir = $this->appRootDir;

        return $gacelaFileConfig;
    }

    private function createFileIo(): FileIoInterface
    {
        return new FileIo();
    }

    private function getGacelaPhpDefaultPath(): string
    {
        return sprintf(
            '%s/%s%s',
            $this->appRootDir,
            self::GACELA_PHP_CONFIG_FILENAME,
            self::GACELA_PHP_CONFIG_EXTENSION,
        );
    }

    private function getGacelaPhpPathFromEnv(): string
    {
        return sprintf(
            '%s/%s-%s%s',
            $this->appRootDir,
            self::GACELA_PHP_CONFIG_FILENAME,
            $this->env(),
            self::GACELA_PHP_CONFIG_EXTENSION,
        );
    }

    private function env(): string
    {
        return AppEnv::current();
    }

    private function createPathFinder(): PathFinderInterface
    {
        return new PathFinder();
    }

    private function createPathNormalizer(): PathNormalizerInterface
    {
        $chain = [];
        foreach ($this->dimensions()->suffixChain($this->env()) as $suffix) {
            $chain[] = new WithSuffixAbsolutePathStrategy($this->appRootDir, $suffix);
        }

        return new AbsolutePathNormalizer([
            AbsolutePathNormalizer::WITHOUT_SUFFIX => new WithoutSuffixAbsolutePathStrategy($this->appRootDir),
            AbsolutePathNormalizer::WITH_SUFFIX => new WithSuffixAbsolutePathStrategy($this->appRootDir, $this->env()),
        ], $chain);
    }
}
