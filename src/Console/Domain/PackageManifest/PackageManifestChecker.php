<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\PackageManifest;

use FilesystemIterator;
use Gacela\Console\Domain\ModuleGraph\PhpImportParser;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function in_array;
use function strlen;

/**
 * Finds imports a package's own manifest does not account for. In the monorepo
 * the root autoloader supplies them; installed on its own, the package fails.
 *
 * A requirement that nothing imports is not reported, because it is often
 * correct: the container may resolve the class at runtime.
 */
final class PackageManifestChecker
{
    public function __construct(
        private readonly PhpImportParser $importParser = new PhpImportParser(),
    ) {
    }

    /**
     * @param list<ComposerPackage> $packages
     *
     * @return list<UndeclaredImport>
     */
    public function check(array $packages, NamespacePackageMap $packageMap): array
    {
        $findings = [];

        foreach ($packages as $package) {
            foreach ($this->undeclaredImportsOf($package, $packageMap, $packages) as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @param list<ComposerPackage> $allPackages
     *
     * @return list<UndeclaredImport>
     */
    private function undeclaredImportsOf(ComposerPackage $package, NamespacePackageMap $packageMap, array $allPackages): array
    {
        // Keyed by the missing package, so only the first import that needs it is
        // reported.
        $findings = [];

        foreach ($this->autoloadedFilesOf($package, $allPackages) as $file) {
            $source = file_get_contents($file);

            if ($source === false) {
                continue;
            }

            foreach ($this->importParser->importsIn($source) as $import) {
                $candidates = $packageMap->packagesProviding($import);
                // A global class, or a namespace this repository does not manage.
                if ($candidates === []) {
                    continue;
                }

                if (in_array($package->name, $candidates, true)) {
                    continue;
                }

                // Where several packages publish one prefix, declaring any of them is
                // enough.
                foreach ($candidates as $candidate) {
                    if ($package->declares($candidate)) {
                        continue 2;
                    }
                }

                $providedBy = implode(' or ', $candidates);

                $findings[$providedBy] ??= new UndeclaredImport($package->name, $import, $providedBy);
            }
        }

        return array_values($findings);
    }

    /**
     * The php files a consumer receives: the ones under the autoload prefixes this
     * package owns.
     *
     * Where two manifests declare the same prefix, the deeper one owns it, or the
     * monorepo root would be held to the imports of every package below it.
     *
     * @param list<ComposerPackage> $allPackages
     *
     * @return list<string>
     */
    private function autoloadedFilesOf(ComposerPackage $package, array $allPackages): array
    {
        $files = [];

        foreach ($package->autoloadPrefixes as $prefix => $directory) {
            if ($directory === '') {
                continue;
            }

            if (!$this->ownsPrefix($package, $prefix, $allPackages)) {
                continue;
            }

            // Composer writes autoload directories with forward slashes on every
            // platform.
            $absolute = $package->rootDir . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, trim($directory, '/\\'));

            if (!is_dir($absolute)) {
                continue;
            }

            foreach ($this->phpFilesIn($absolute) as $file) {
                // Keyed by path, so two prefixes for one directory yield it once.
                $files[$file] = $file;
            }
        }

        $paths = array_values($files);
        sort($paths);

        return $paths;
    }

    /**
     * @param list<ComposerPackage> $allPackages
     */
    private function ownsPrefix(ComposerPackage $package, string $prefix, array $allPackages): bool
    {
        foreach ($allPackages as $other) {
            if ($other->name === $package->name) {
                continue;
            }

            if (!isset($other->autoloadPrefixes[$prefix])) {
                continue;
            }

            // Deeper root wins: the sub-package is the one whose manifest a
            // reader has to fix, and it is the one published on its own.
            if (strlen($other->rootDir) > strlen($package->rootDir)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $directory): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
