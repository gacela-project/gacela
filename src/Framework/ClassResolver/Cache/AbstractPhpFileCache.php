<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\Cache;

use Gacela\Framework\Cache\FileCache;

use function array_keys;
use function sha1;
use function str_ends_with;
use function substr;

use const DIRECTORY_SEPARATOR;

abstract class AbstractPhpFileCache implements CacheInterface
{
    /** @var array<class-string,array<string,string>> */
    private static array $cache = [];

    /** @var array<class-string,string> */
    private static array $filenames = [];

    /** @var array<class-string,true> */
    private static array $dirty = [];

    private static bool $batching = false;

    public function __construct(
        private readonly string $cacheDir,
        private readonly string $appRootDir = '',
        private readonly string $bootstrapFingerprint = '',
    ) {
        self::$cache[static::class] = $this->getExistingCache();
        self::$filenames[static::class] = $this->computeAbsoluteFilename();
    }

    /**
     * @internal
     *
     * @return array<string,string>
     */
    public static function all(): array
    {
        return self::$cache[static::class] ?? [];
    }

    /**
     * Clears the in-memory entries of every file-backed cache, so
     * `Gacela::resetCache()` does not have to know the subclasses.
     *
     * @internal
     */
    public static function resetCache(): void
    {
        self::$cache = [];
        self::$filenames = [];
        self::$dirty = [];
        self::$batching = false;
    }

    /**
     * Clears one subclass's in-memory entries and any shared batch state. For tests
     * that isolate a single cache; the framework calls {@see resetCache()}.
     *
     * @internal
     */
    public static function clearStaticCache(): void
    {
        self::$cache[static::class] = [];
        unset(self::$dirty[static::class]);
        self::$batching = false;
    }

    /**
     * Collect put() calls in memory without touching disk, for operations that
     * would otherwise rewrite the full file for each of hundreds of entries. The
     * batch is shared by every file-backed cache.
     */
    public static function beginBatch(): void
    {
        self::$batching = true;
    }

    /**
     * Write the collected puts to disk, one atomic write per cache class that
     * changed. Does nothing when no batch was started.
     */
    public static function commitBatch(): void
    {
        if (!self::$batching) {
            return;
        }

        self::$batching = false;

        foreach (array_keys(self::$dirty) as $class) {
            $filename = self::$filenames[$class] ?? null;
            if ($filename === null) {
                continue;
            }

            FileCache::writeAtomically($filename, self::$cache[$class] ?? []);
        }

        self::$dirty = [];
    }

    public static function isBatching(): bool
    {
        return self::$batching;
    }

    public function has(string $cacheKey): bool
    {
        return isset(self::$cache[static::class][$cacheKey]);
    }

    public function get(string $cacheKey): string
    {
        return self::$cache[static::class][$cacheKey];
    }

    /**
     * @return array<string,string>
     */
    public function getAll(): array
    {
        return static::all();
    }

    public function put(string $cacheKey, string $className): void
    {
        if (isset(self::$cache[static::class][$cacheKey])
            && self::$cache[static::class][$cacheKey] === $className
        ) {
            return;
        }

        self::$cache[static::class][$cacheKey] = $className;

        // Registered on every write, because resetCache() empties the registry
        // and commitBatch() drops a dirty cache that has no filename.
        self::$filenames[static::class] = $this->computeAbsoluteFilename();

        if (self::$batching) {
            self::$dirty[static::class] = true;
            return;
        }

        FileCache::writeAtomically(self::$filenames[static::class], self::$cache[static::class]);
    }

    /**
     * Where a cache file for this app lives. The directory can be shared between
     * applications (it defaults to the system temp dir), so the filename embeds a
     * hash of the app root.
     */
    public static function absoluteFilename(
        string $cacheDir,
        string $baseFilename,
        string $appRootDir,
        string $bootstrapFingerprint = '',
    ): string {
        if ($appRootDir === '') {
            return $cacheDir . DIRECTORY_SEPARATOR . $baseFilename;
        }

        $base = str_ends_with($baseFilename, '.php')
            ? substr($baseFilename, 0, -4)
            : $baseFilename;

        // Two bootstraps of one app root with different resolution inputs each
        // get their own file. The fingerprint is not in the keys, so those stay
        // readable for doctor and the debug commands.
        $suffix = $bootstrapFingerprint === '' ? '' : '-' . $bootstrapFingerprint;

        return $cacheDir . DIRECTORY_SEPARATOR . $base . '-' . substr(sha1($appRootDir), 0, 12) . $suffix . '.php';
    }

    abstract protected function getCacheFilename(): string;

    /**
     * @return array<string,string>
     */
    private function getExistingCache(): array
    {
        /** @var array<string,string> $content */
        $content = FileCache::readArray($this->computeAbsoluteFilename()) ?? [];

        return $content;
    }

    private function computeAbsoluteFilename(): string
    {
        return self::absoluteFilename($this->cacheDir, $this->getCacheFilename(), $this->appRootDir, $this->bootstrapFingerprint);
    }
}
