<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\PackageManifest;

use function is_array;

/**
 * Which package provides a namespace, from `vendor/composer/installed.json` and
 * the repository's own manifests. No class is loaded.
 *
 * The longest prefix wins, as in Composer: a monorepo publishes `Gacela\` and
 * `Gacela\LaravelBridge\` as separate packages.
 */
final class NamespacePackageMap
{
    /**
     * @param array<string, list<string>> $prefixToPackages
     */
    private function __construct(
        private readonly array $prefixToPackages,
    ) {
    }

    /**
     * @param list<ComposerPackage> $localPackages
     * @param list<mixed> $installedPackages the `packages` array of installed.json
     */
    public static function from(array $localPackages, array $installedPackages): self
    {
        $packages = $localPackages;

        foreach ($installedPackages as $installed) {
            if (!is_array($installed)) {
                continue;
            }

            $package = ComposerPackage::fromDecodedJson($installed, '');

            if ($package instanceof ComposerPackage) {
                $packages[] = $package;
            }
        }

        $map = [];

        foreach ($packages as $package) {
            foreach ($package->autoloadPrefixes as $prefix => $_directory) {
                // Every package is kept, not only the first: illuminate/support and
                // illuminate/collections both publish `Illuminate\Support\`.
                $map[$prefix][$package->name] = $package->name;
            }
        }

        $claims = [];

        foreach ($map as $prefix => $claimants) {
            $claims[$prefix] = array_values($claimants);
        }

        return new self($claims);
    }

    /**
     * Every package that could provide this class name: the ones sharing the
     * longest prefix that matches it.
     *
     * @return list<string>
     */
    public function packagesProviding(string $className): array
    {
        $prefix = Psr4Prefixes::longestMatching($this->prefixToPackages, $className);

        if ($prefix === null) {
            return [];
        }

        $packages = $this->prefixToPackages[$prefix];
        sort($packages);

        return $packages;
    }

}
