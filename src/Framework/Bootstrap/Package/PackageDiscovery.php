<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap\Package;

use Closure;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Bootstrap\SetupGacelaInterface;
use Gacela\Framework\Config\FileIoInterface;
use Gacela\Framework\Config\GacelaFileConfig\Factory\GacelaConfigUsingGacelaPhpFileFactory;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;

use function in_array;

/**
 * Merges the Gacela configuration installed packages declare:
 *
 * ```json
 * { "extra": { "gacela": { "config": "config/gacela.php" } } }
 * ```
 *
 * That file returns a `callable(GacelaConfig): void`, like a project's own
 * `gacela.php`.
 *
 * Packages are merged in Composer's installed order, which no application
 * controls, and the project's configuration after all of them.
 *
 * A discovered config is arbitrary PHP that runs inside `Gacela::bootstrap()`.
 * `GacelaConfig::dontDiscover()` refuses a package, or all with `['*']`, and
 * its file is then never opened.
 */
final class PackageDiscovery
{
    /**
     * Refuses every package, installed now or later. Public because `doctor` has
     * to know that this one entry names no package.
     */
    public const string EVERYTHING = '*';

    /** @var ?Closure(PackageConfigCache): void */
    private ?Closure $deferredCacheWrite = null;

    /**
     * @param ?Closure(): string $cacheDirProvider where to remember the resolved
     *                                             list of declarations, or null.
     *                                             A closure, because asking `Config`
     *                                             creates the cache directory.
     */
    public function __construct(
        private readonly string $appRootDir,
        private readonly SetupGacelaInterface $setup,
        private readonly FileIoInterface $fileIo,
        private readonly ?Closure $cacheDirProvider = null,
    ) {
    }

    /**
     * Every discovered package's configuration, merged into the setup and
     * assembled, in merge order.
     *
     * @param list<string> $dontDiscover Composer package names, matched exactly,
     *                                   or `['*']` to read nothing
     *
     * @return list<GacelaConfigFileInterface>
     */
    public function discover(array $dontDiscover, bool $deferCache = false): array
    {
        PackageDiscoveryRegistry::reset();
        $this->deferredCacheWrite = null;

        // Checked before the disk is touched.
        if (in_array(self::EVERYTHING, $dontDiscover, true)) {
            PackageDiscoveryRegistry::disable();

            return [];
        }

        $configFiles = [];
        $position = 0;

        foreach ($this->declarations($deferCache) as $declaration) {
            if (in_array($declaration->name, $dontDiscover, true)) {
                PackageDiscoveryRegistry::refuse(RefusedPackage::optedOut($declaration));
                continue;
            }

            // A missing file must not stop the boot, or `composer require` could
            // break an application. `doctor` reports it.
            if (!$this->fileIo->existsFile($declaration->configFile)) {
                PackageDiscoveryRegistry::refuse(RefusedPackage::missingFile($declaration));
                continue;
            }

            $factory = new GacelaConfigUsingGacelaPhpFileFactory(
                $declaration->configFile,
                $this->setup,
                $this->fileIo,
            );

            $packageSetup = $factory->createSetup();

            if (!$packageSetup instanceof SetupGacela) {
                PackageDiscoveryRegistry::refuse(RefusedPackage::notCallable($declaration));
                continue;
            }

            // Merges into the base setup and assembles from the memoized setup
            // above, so the file is read once.
            $configFile = $factory->createGacelaFileConfig();
            $configFiles[] = $configFile;

            PackageDiscoveryRegistry::record(new DiscoveredPackage(
                $declaration->name,
                $declaration->configFile,
                ++$position,
                PackageContribution::of($packageSetup, $configFile),
                $declaration->sources,
            ));
        }

        return $configFiles;
    }

    /**
     * @param ?Closure(): string $cacheDirProvider
     */
    public function persistDeferredCache(?Closure $cacheDirProvider): void
    {
        $write = $this->deferredCacheWrite;
        $this->deferredCacheWrite = null;

        if ($write instanceof Closure && $cacheDirProvider instanceof Closure) {
            $write(new PackageConfigCache($cacheDirProvider(), $this->appRootDir));
        }
    }

    /**
     * @return list<PackageConfigDeclaration>
     */
    private function declarations(bool $deferCache): array
    {
        $reader = new InstalledPackagesReader($this->appRootDir);
        $fingerprint = $reader->fingerprint();

        // No `installed.json`: nothing was installed through Composer here.
        if ($fingerprint === null) {
            return [];
        }

        // Built here rather than in the constructor, so an application with no
        // `installed.json` never asks where the cache directory is.
        $cache = $deferCache ? null : $this->cache();

        $cached = $cache?->read($fingerprint);

        if ($cached !== null) {
            return $cached;
        }

        $declarations = (new PackageConfigFinder($reader))->find();

        if ($deferCache) {
            $this->deferredCacheWrite = static function (PackageConfigCache $cache) use ($fingerprint, $declarations): void {
                // Every boot with an environment file gets here.
                if ($cache->read($fingerprint) === null) {
                    $cache->write($fingerprint, $declarations);
                }
            };
        } else {
            $cache?->write($fingerprint, $declarations);
        }

        return $declarations;
    }

    private function cache(): ?PackageConfigCache
    {
        $provider = $this->cacheDirProvider;

        return $provider instanceof Closure ? new PackageConfigCache($provider(), $this->appRootDir) : null;
    }
}
