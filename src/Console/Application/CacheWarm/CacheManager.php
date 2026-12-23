<?php

declare(strict_types=1);

namespace Gacela\Console\Application\CacheWarm;

use Gacela\Framework\Bootstrap\Package\PackageConfigCache;
use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\Cache\GlobLiteral;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;
use Gacela\Framework\ClassResolver\Cache\ClassNamePhpCache;
use Gacela\Framework\ClassResolver\Cache\CustomServicesPhpCache;
use Gacela\Framework\ClassResolver\ClassResolverCache;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Container\SharedPlanCache;
use Gacela\Framework\Plugins\Membership\MembershipCache;

use function array_filter;
use function array_map;
use function array_merge;
use function file_exists;
use function filesize;
use function glob;
use function substr;

final class CacheManager
{
    private const CACHE_FILENAMES = [
        ClassNamePhpCache::FILENAME,
        CustomServicesPhpCache::FILENAME,
        MembershipCache::FILENAME,
        SharedPlanCache::FILENAME,
        PackageConfigCache::FILENAME,
    ];

    /**
     * @return list<string>
     */
    public function clearCache(): array
    {
        $failed = [];
        foreach ($this->existingCacheFiles() as $cacheFile) {
            if (!FileCache::delete($cacheFile)) {
                $failed[$cacheFile] = $cacheFile;
            }
        }

        // `put()` skips an entry it already holds, so the entries read from the
        // removed files would never be written back.
        AbstractPhpFileCache::resetCache();

        // Prevent the shutdown handler from writing the removed plan cache back.
        SharedPlanCache::resetCache();

        return array_values($failed);
    }

    /**
     * @return list<string>
     */
    public function warmCacheFilePaths(): array
    {
        return [
            $this->getCacheFilePath(),
            AbstractPhpFileCache::absoluteFilename($this->cacheDir(), CustomServicesPhpCache::FILENAME, Config::getInstance()->getAppRootDir()),
        ];
    }

    /**
     * Absolute path of the primary warm cache (the class-resolution cache
     * written by cache:warm) -- the current bootstrap's file, fingerprint
     * included, or the report would name a path nothing writes (#681).
     */
    public function getCacheFilePath(): string
    {
        return AbstractPhpFileCache::absoluteFilename(
            $this->cacheDir(),
            ClassNamePhpCache::FILENAME,
            Config::getInstance()->getAppRootDir(),
            ClassResolverCache::bootstrapFingerprint(),
        );
    }

    public function cacheFileExists(): bool
    {
        return file_exists($this->getCacheFilePath());
    }

    public function getCacheFileSize(): int
    {
        $cacheFile = $this->getCacheFilePath();

        if (!file_exists($cacheFile)) {
            return 0;
        }

        return (int) filesize($cacheFile);
    }

    public function getFormattedCacheFileSize(): string
    {
        return BytesFormatter::format($this->getCacheFileSize());
    }

    /**
     * Every managed cache file that currently exists, mapped to its human-readable size.
     * Captured before clearCache() removes them so callers can report what was cleared.
     *
     * @return array<string, string>
     */
    public function getExistingCacheFilesWithSize(): array
    {
        $result = [];
        foreach ($this->existingCacheFiles() as $cacheFile) {
            $result[$cacheFile] = BytesFormatter::format((int) filesize($cacheFile));
        }

        return $result;
    }

    /**
     * @return array<string>
     */
    private function existingCacheFiles(): array
    {
        return array_filter(
            $this->allCacheFilePaths(),
            file_exists(...),
        );
    }

    /**
     * @return list<string>
     */
    private function allCacheFilePaths(): array
    {
        $cacheDir = $this->cacheDir();
        $appRoot = Config::getInstance()->getAppRootDir();

        // Every spelling: the app-scoped name `put()` writes, the unscoped one
        // written before the caches were scoped, and every bootstrap
        // fingerprint of the class-name and plugin membership caches (#681) -- `cache:clear` that
        // left one entrypoint's file behind would leave the stale answers it
        // holds reachable.
        return array_merge(
            array_map(
                static fn (string $filename): string => AbstractPhpFileCache::absoluteFilename($cacheDir, $filename, $appRoot),
                self::CACHE_FILENAMES,
            ),
            array_map(
                static fn (string $filename): string => $cacheDir . DIRECTORY_SEPARATOR . $filename,
                self::CACHE_FILENAMES,
            ),
            $this->fingerprintedFiles($cacheDir, ClassNamePhpCache::FILENAME, $appRoot),
            $this->fingerprintedFiles($cacheDir, MembershipCache::FILENAME, $appRoot),
        );
    }

    /**
     * @return list<string>
     */
    private function fingerprintedFiles(string $cacheDir, string $filename, string $appRoot): array
    {
        if ($appRoot === '') {
            return [];
        }

        $appScoped = AbstractPhpFileCache::absoluteFilename($cacheDir, $filename, $appRoot);

        // The app-scoped name minus `.php`, plus one fingerprint segment.
        return glob(GlobLiteral::escape(substr($appScoped, 0, -4)) . '-*.php') ?: [];
    }

    private function cacheDir(): string
    {
        return Config::getInstance()->getCacheDir();
    }
}
