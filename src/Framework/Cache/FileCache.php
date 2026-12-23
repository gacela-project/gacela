<?php

declare(strict_types=1);

namespace Gacela\Framework\Cache;

use Error;
use Gacela\Framework\Event\Cache\CacheClearedEvent;
use Gacela\Framework\Event\Cache\CacheWriteFailedEvent;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;

use function array_key_exists;
use function bin2hex;
use function count;
use function dirname;
use function fclose;
use function filemtime;
use function filesize;
use function flock;
use function fopen;
use function function_exists;
use function glob;
use function is_array;
use function is_file;
use function is_int;
use function lstat;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function random_bytes;
use function rename;
use function rtrim;
use function sha1;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function time;
use function trim;
use function unlink;

use function var_export;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_UN;
use const PREG_OFFSET_CAPTURE;

/**
 * Small, typed, file-backed cache primitive.
 *
 * Fixed behaviour (intentionally NOT pluggable in v1):
 *   - Serialization: {@see var_export}. Entries must be `var_export`-safe.
 *   - Atomic write: stage to a sibling `.tmp`, then {@see rename}.
 *   - Key hashing: {@see sha1}.
 *   - Eviction: none. Entries live until TTL expiry or explicit {@see clear}.
 *   - Concurrency: per-file atomic rename + an index-file `flock` for batch commits.
 *   - Opcode cache: {@see opcache_invalidate} invoked on write when available.
 *   - Degradation: an unusable directory disables persistence; entries then
 *     live only in memory (see {@see isPersistent}).
 *
 * @template T
 */
final class FileCache
{
    use EventDispatchingCapabilities;

    private const INDEX_FILENAME = '.gacela-filecache.lock';

    public readonly string $directory;

    /** @var array<string,true> */
    private static array $failedWrites = [];

    /** @var array<string, array{value: T, expiresAt: int|null}> */
    private array $memory = [];

    private bool $batching = false;

    /** @var array<string, array{value: T, expiresAt: int|null}> */
    private array $batchPending = [];

    public function __construct(
        string $directory,
        public readonly int $defaultTtl = 0,
    ) {
        $this->directory = $this->normalizeDirectory($directory);
        // Probe eagerly so a usable directory exists right after construction,
        // also when it was removed since an earlier cache used it.
        WritableDirectory::isUsable($this->directory);
        WritableDirectory::recreate($this->directory);
    }

    public function isPersistent(): bool
    {
        return WritableDirectory::isUsable($this->directory);
    }

    /**
     * @return T|null
     */
    public function get(string $key): mixed
    {
        $entry = $this->loadEntry($key);
        if ($entry === null) {
            return null;
        }

        return $entry['value'];
    }

    /**
     * Same TTL contract as {@see CacheStorageInterface::set()}: a positive
     * lifetime expires that many seconds from now, 0 stores without expiry
     * (which is also this cache's default), and a negative one is already
     * expired when written -- the tests use that to exercise eviction without
     * sleeping.
     *
     * @param T $value
     */
    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $expiresAt = CacheExpiry::fromTtl($ttl ?? $this->defaultTtl);

        /** @var array{value: T, expiresAt: int|null} $entry */
        $entry = ['value' => $value, 'expiresAt' => $expiresAt];

        $this->memory[$key] = $entry;

        if ($this->batching) {
            $this->batchPending[$key] = $entry;

            return;
        }

        $this->writeEntryToDisk($key, $entry);
    }

    public function has(string $key): bool
    {
        return $this->loadEntry($key) !== null;
    }

    public function forget(string $key): void
    {
        unset($this->memory[$key], $this->batchPending[$key]);
        $this->deleteEntryFile($key);
    }

    public function clear(): void
    {
        $this->memory = [];
        $this->batchPending = [];

        foreach ($this->cacheFiles() as $file) {
            self::delete($file);
        }
    }

    public function beginBatch(): void
    {
        $this->batching = true;
    }

    /**
     * Flush the in-memory batch to disk under an index-level {@see flock}, so
     * concurrent commit-batches serialize instead of racing each other's writes.
     */
    public function commitBatch(): void
    {
        if (!$this->batching) {
            return;
        }

        $this->batching = false;

        if ($this->batchPending === []) {
            return;
        }

        $pending = $this->batchPending;
        $this->batchPending = [];

        $indexPath = CacheFilePath::inDirectory($this->directory, self::INDEX_FILENAME);

        // Nowhere to write: the entries are already in memory, which is the
        // whole of what a cache with no directory holds. There is no index to
        // lock and nothing for the fallback below to write.
        if ($indexPath === null) {
            return;
        }

        $handle = @fopen($indexPath, 'c');

        if ($handle === false) {
            foreach ($pending as $key => $entry) {
                $this->writeEntryToDisk($key, $entry);
            }

            return;
        }

        flock($handle, LOCK_EX);

        try {
            foreach ($pending as $key => $entry) {
                $this->writeEntryToDisk($key, $entry);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function stats(): FileCacheStats
    {
        $files = $this->cacheFiles();
        $bytes = 0;
        $oldestAt = null;
        $newestAt = null;

        foreach ($files as $file) {
            $bytes += (int) filesize($file);
            $mtime = (int) filemtime($file);

            if ($oldestAt === null || $mtime < $oldestAt) {
                $oldestAt = $mtime;
            }

            if ($newestAt === null || $mtime > $newestAt) {
                $newestAt = $mtime;
            }
        }

        return new FileCacheStats(
            entries: count($files),
            bytes: $bytes,
            oldestAt: $oldestAt,
            newestAt: $newestAt,
        );
    }

    /**
     * The array a cache file returns, or null when the file is missing, does
     * not parse, or returns anything else: a miss, so the next write replaces
     * it. A shared cache directory gets truncated and emptied by full disks and
     * by other processes, and one bad file must not fail every bootstrap.
     *
     * @return array<array-key, mixed>|null
     */
    public static function readArray(string $file): ?array
    {
        if (!self::isSafeToRead($file)) {
            return null;
        }

        try {
            /**
             * @var mixed $data
             *
             * @psalm-suppress UnresolvableInclude The shared guard checks this dynamic cache path.
             */
            $data = require $file;
        } catch (Error) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    public static function isSafeToRead(string $file): bool
    {
        $stat = @lstat($file);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return false;
        }

        if (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid()) {
            return false;
        }

        if (DIRECTORY_SEPARATOR !== '/') {
            return true;
        }

        $directoryPermissions = @fileperms(dirname($file));

        return ($stat['mode'] & 0022) === 0
            && $directoryPermissions !== false
            && (($directoryPermissions & 0022) === 0 || ($directoryPermissions & 01000) !== 0);
    }

    /**
     * @return list<string>
     */
    public static function failedWrites(): array
    {
        return array_keys(self::$failedWrites);
    }

    /**
     * @param list<string>|null $files
     */
    public static function resetWriteFailures(?array $files = null): void
    {
        if ($files === null) {
            self::$failedWrites = [];

            return;
        }

        foreach ($files as $file) {
            unset(self::$failedWrites[$file]);
        }
    }

    /**
     * Atomically write a PHP-returning file, staging to a sibling `.tmp` then
     * renaming. Returns false instead of throwing or warning when the directory
     * is unusable or the write fails, so callers can degrade gracefully.
     *
     * @param mixed $value any `var_export`-safe payload
     */
    public static function writeAtomically(string $file, mixed $value): bool
    {
        return self::writeContentsAtomically($file, sprintf('<?php return %s;', var_export($value, true)));
    }

    /**
     * Atomically write pre-rendered file contents, staging to a sibling `.tmp`
     * then renaming. Shares the writability short-circuit and false-on-failure
     * guarantees of {@see writeAtomically}, without wrapping/serializing the
     * payload, so callers can persist raw content (compiled PHP source, reports,
     * text artifacts) through the same primitive.
     */
    public static function writeContentsAtomically(string $file, string $content): bool
    {
        if (!WritableDirectory::isUsable(dirname($file))) {
            return self::failedWrite($file);
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (!self::writePrivateFile($tmp, $content)
            && (!WritableDirectory::recreate(dirname($file)) || !self::writePrivateFile($tmp, $content))
        ) {
            @unlink($tmp);

            return self::failedWrite($file);
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return self::failedWrite($file);
        }

        self::invalidateOpcacheFor($file);

        unset(self::$failedWrites[$file]);

        return true;
    }

    public static function discardForWrite(string $file): bool
    {
        if (!self::delete($file)) {
            return self::failedWrite($file);
        }

        unset(self::$failedWrites[$file]);

        return true;
    }

    /**
     * Remove a cache file the same way this class writes one: tolerate an
     * already-absent file (read-only dir, race) and invalidate any compiled
     * opcode so a stale bytecode copy is not served after the file is gone.
     * Shared by every Gacela cache-clear path so they stay consistent.
     */
    public static function delete(string $file): bool
    {
        if (!file_exists($file)) {
            return true;
        }

        @unlink($file);
        clearstatcache(true, $file);
        if (file_exists($file)) {
            return false;
        }

        self::invalidateOpcacheFor($file);
        if (self::shouldDispatch(CacheClearedEvent::class)) {
            self::dispatchEvent(new CacheClearedEvent($file));
        }

        return true;
    }

    /**
     * Resolve an entry from memory or disk, transparently evicting anything past TTL.
     *
     * @return array{value: T, expiresAt: int|null}|null
     */
    private function loadEntry(string $key): ?array
    {
        if (isset($this->memory[$key])) {
            $entry = $this->memory[$key];

            if ($this->isExpired($entry)) {
                unset($this->memory[$key]);
                $this->deleteEntryFile($key);

                return null;
            }

            return $entry;
        }

        $entry = $this->readEntry($key);
        if ($entry === null) {
            return null;
        }

        if ($this->isExpired($entry)) {
            $this->deleteEntryFile($key);

            return null;
        }

        $this->memory[$key] = $entry;

        return $entry;
    }

    /**
     * @param array{value: T, expiresAt: int|null} $entry
     */
    private function isExpired(array $entry): bool
    {
        return $entry['expiresAt'] !== null && $entry['expiresAt'] <= time();
    }

    /**
     * Null when there is no directory to hold the entry, which is how every
     * caller below knows not to touch the disk at all.
     */
    private function entryPath(string $key): ?string
    {
        return CacheFilePath::forEntry($this->directory, $key);
    }

    /**
     * @return array{value: T, expiresAt: int|null}|null
     */
    private function readEntry(string $key): ?array
    {
        $file = $this->entryPath($key);

        if ($file === null) {
            return null;
        }

        if (!is_file($file)) {
            $file = CacheFilePath::forLegacyEntry($this->directory, $key);
        }

        $entry = $file === null ? null : self::readArray($file);

        if ($entry === null || !array_key_exists('value', $entry)) {
            return null;
        }

        $expiresAt = $entry['expiresAt'] ?? null;

        if ($expiresAt !== null && !is_int($expiresAt)) {
            return null;
        }

        /** @var T $value */
        $value = $entry['value'];

        return ['value' => $value, 'expiresAt' => $expiresAt];
    }

    private function deleteEntryFile(string $key): void
    {
        $path = $this->entryPath($key);

        if ($path === null) {
            return;
        }

        self::delete($path);
        $legacy = CacheFilePath::forLegacyEntry($this->directory, $key);
        if ($legacy !== null) {
            self::delete($legacy);
        }
    }

    /**
     * The key may come from an array, where PHP stores `'2024'` as an int.
     *
     * @param array{value: T, expiresAt: int|null} $entry
     */
    private function writeEntryToDisk(string|int $key, array $entry): void
    {
        $path = $this->entryPath((string) $key);

        // A cache with nowhere to write keeps its entries in memory, as the
        // class documents. Writing anyway put them at the filesystem root.
        if ($path === null) {
            return;
        }

        self::writeAtomically($path, $entry);
    }

    /**
     * @phpstan-impure
     */
    private static function writePrivateFile(string $file, string $content): bool
    {
        $previousMask = umask(0077);
        try {
            $handle = @fopen($file, 'xb');
        } finally {
            umask($previousMask);
        }

        if ($handle === false) {
            return false;
        }

        try {
            return @fwrite($handle, $content) === strlen($content);
        } finally {
            fclose($handle);
        }
    }

    private static function failedWrite(string $file): false
    {
        self::$failedWrites[$file] = true;
        if (self::shouldDispatch(CacheWriteFailedEvent::class)) {
            self::dispatchEvent(new CacheWriteFailedEvent($file));
        }

        return false;
    }

    private static function invalidateOpcacheFor(string $file): void
    {
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    /**
     * @return list<string>
     */
    private function cacheFiles(): array
    {
        $pattern = CacheFilePath::pattern($this->directory);

        if ($pattern === null) {
            return [];
        }

        $legacyPattern = CacheFilePath::legacyPattern($this->directory);
        $legacyFiles = $legacyPattern === null ? [] : (glob($legacyPattern) ?: []);

        return [...(glob($pattern) ?: []), ...$legacyFiles];
    }

    /**
     * Defensive normalization of the cache directory input:
     *
     *   - trim surrounding whitespace
     *   - if a Windows-style absolute path (e.g. `C:\...`) is embedded mid-string,
     *     keep only the substring from the last such occurrence. This protects against
     *     callers that accidentally concatenate `getcwd()` with an already-absolute
     *     path such as `sys_get_temp_dir()` on Windows
     *   - fold both `/` and `\` to `DIRECTORY_SEPARATOR`, preserving a leading
     *     `\\` UNC prefix on Windows
     *   - collapse runs of the separator and trim trailing separators
     */

    private function normalizeDirectory(string $dir): string
    {
        $dir = trim($dir);

        $count = preg_match_all('#[A-Za-z]:[\\\\/]#', $dir, $matches, PREG_OFFSET_CAPTURE);
        if ($count !== false && $count > 1) {
            $positions = $matches[0];
            $lastOffset = $positions[$count - 1][1];
            if ($lastOffset > 0) {
                $dir = substr($dir, $lastOffset);
            }
        }

        $dir = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dir);

        $uncPrefix = '';
        if (DIRECTORY_SEPARATOR === '\\' && str_starts_with($dir, '\\\\')) {
            $uncPrefix = '\\\\';
            $dir = substr($dir, 2);
        }

        $collapsed = preg_replace(
            '#' . preg_quote(DIRECTORY_SEPARATOR, '#') . '{2,}#',
            DIRECTORY_SEPARATOR,
            $dir,
        );
        $dir = $collapsed ?? $dir;

        return $uncPrefix . rtrim($dir, '/\\');
    }
}
