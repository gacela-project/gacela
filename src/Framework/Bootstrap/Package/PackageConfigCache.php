<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap\Package;

use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;

use function array_map;
use function is_array;
use function is_string;

/**
 * Which packages declare a Gacela config, remembered between boots, because
 * decoding `installed.json` is slow. The key is that file's fingerprint, so a
 * `composer install` invalidates it.
 *
 * The declarations are cached before any opt-out is applied, so editing
 * `dontDiscover()` does not require clearing the cache.
 */
final class PackageConfigCache
{
    public const string FILENAME = 'gacela-discovered-packages.php';

    public function __construct(
        private readonly string $cacheDir,
        private readonly string $appRootDir,
    ) {
    }

    public function path(): string
    {
        return AbstractPhpFileCache::absoluteFilename($this->cacheDir, self::FILENAME, $this->appRootDir);
    }

    /**
     * The declarations this fingerprint was cached with, or null when there is no
     * usable entry for it.
     *
     * @return list<PackageConfigDeclaration>|null
     */
    public function read(string $fingerprint): ?array
    {
        $cached = FileCache::readArray($this->path());

        if ($cached === null) {
            return null;
        }

        $cachedFingerprint = $cached['fingerprint'] ?? null;

        if (!is_string($cachedFingerprint) || $cachedFingerprint !== $fingerprint) {
            return null;
        }

        $packages = $cached['packages'] ?? null;

        if (!is_array($packages)) {
            return null;
        }

        $declarations = [];

        foreach ($packages as $row) {
            if (!is_array($row)) {
                return null;
            }

            $declaration = PackageConfigDeclaration::fromArray($row);

            // One unreadable row makes the whole entry unusable, or the
            // application would boot with only some of its packages.
            if (!$declaration instanceof PackageConfigDeclaration) {
                return null;
            }

            $declarations[] = $declaration;
        }

        return $declarations;
    }

    /**
     * @param list<PackageConfigDeclaration> $declarations
     */
    public function write(string $fingerprint, array $declarations): void
    {
        FileCache::writeAtomically($this->path(), [
            'fingerprint' => $fingerprint,
            'packages' => array_map(
                static fn (PackageConfigDeclaration $declaration): array => $declaration->toArray(),
                $declarations,
            ),
        ]);
    }
}
