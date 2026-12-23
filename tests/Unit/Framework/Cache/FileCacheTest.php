<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\Cache;

use Gacela\Framework\Cache\CacheFilePath;
use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\Cache\FileCacheStats;
use GacelaTest\Feature\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use ReflectionMethod;
use RuntimeException;

use function count;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function function_exists;
use function glob;
use function is_dir;
use function mkdir;
use function restore_error_handler;
use function scandir;
use function set_error_handler;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class FileCacheTest extends TestCase
{
    private string $cacheDir;

    /** @var FileCache<mixed> */
    private FileCache $cache;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/gacela-filecache-test-' . uniqid('', true);
        $this->cache = new FileCache($this->cacheDir);
    }

    protected function tearDown(): void
    {
        DirectoryUtil::removeDir($this->cacheDir);
    }

    public function test_stats_and_clear_match_a_literal_cache_directory(): void
    {
        $directory = $this->cacheDir . DIRECTORY_SEPARATOR . 'cache[v1]{eu,us}';
        $cache = new FileCache($directory);
        $cache->put('answer', 42);

        $legacy = $directory . DIRECTORY_SEPARATOR . sha1('legacy') . '.php';
        file_put_contents($legacy, "<?php return ['value' => 'old', 'expiresAt' => null];");
        self::assertSame(2, $cache->stats()->entries);

        $cache->clear();

        self::assertSame(0, $cache->stats()->entries);
        self::assertFileDoesNotExist($legacy);
        self::assertNull((new FileCache($directory))->get('answer'));
    }

    public function test_stats_and_clear_ignore_foreign_files(): void
    {
        $foreign = ['gacela-merged-config-v2-abc.php', 'gacela-class-names-abc.php', 'gacela-container-plans-abc.php', 'other.php', 'notes.txt', str_repeat('a', 39) . '.php', str_repeat('a', 41) . '.php', str_repeat('g', 40) . '.php'];
        foreach ($foreign as $name) {
            file_put_contents($this->cacheDir . DIRECTORY_SEPARATOR . $name, '<?php return [];');
        }

        $this->cache->put('answer', 42);
        self::assertSame(1, $this->cache->stats()->entries);

        $this->cache->clear();

        foreach ($foreign as $name) {
            self::assertFileExists($this->cacheDir . DIRECTORY_SEPARATOR . $name);
        }

        self::assertSame(0, $this->cache->stats()->entries);
        self::assertNull($this->cache->get('answer'));
    }

    public function test_legacy_entries_are_read_counted_and_forgotten(): void
    {
        $legacy = $this->cacheDir . DIRECTORY_SEPARATOR . sha1('legacy') . '.php';
        file_put_contents($legacy, "<?php return ['value' => 'old', 'expiresAt' => null];");

        self::assertSame('old', $this->cache->get('legacy'));
        self::assertSame(1, $this->cache->stats()->entries);
        $this->cache->forget('legacy');

        self::assertFileDoesNotExist($legacy);
        self::assertNull((new FileCache($this->cacheDir))->get('legacy'));
    }

    public function test_clear_removes_legacy_entries(): void
    {
        $legacy = $this->cacheDir . DIRECTORY_SEPARATOR . sha1('legacy') . '.php';
        file_put_contents($legacy, "<?php return ['value' => 'old', 'expiresAt' => null];");

        $uppercase = $this->cacheDir . DIRECTORY_SEPARATOR . str_repeat('A', 40) . '.php';
        file_put_contents($uppercase, "<?php return ['value' => 'old', 'expiresAt' => null];");
        $this->cache->clear();

        self::assertFileDoesNotExist($legacy);
        self::assertFileDoesNotExist($uppercase);
        self::assertNull((new FileCache($this->cacheDir))->get('legacy'));
    }

    public function test_new_entry_takes_precedence_and_forget_removes_both_names(): void
    {
        $legacy = $this->cacheDir . DIRECTORY_SEPARATOR . sha1('answer') . '.php';
        file_put_contents($legacy, "<?php return ['value' => 'old', 'expiresAt' => null];");
        $this->cache->put('answer', 'new');

        self::assertFileExists($legacy);
        self::assertSame('new', (new FileCache($this->cacheDir))->get('answer'));
        $this->cache->forget('answer');

        self::assertFileDoesNotExist($legacy);
        self::assertNull((new FileCache($this->cacheDir))->get('answer'));
    }

    public function test_an_invalid_new_entry_does_not_revive_a_legacy_entry(): void
    {
        file_put_contents($this->cacheDir . DIRECTORY_SEPARATOR . sha1('answer') . '.php', "<?php return ['value' => 'old', 'expiresAt' => null];");
        $this->cache->put('answer', 'new');
        $file = CacheFilePath::forEntry($this->cacheDir, 'answer');
        self::assertNotNull($file);
        file_put_contents($file, '<?php return [];');

        self::assertNull((new FileCache($this->cacheDir))->get('answer'));
    }

    /**
     * The directory is shared and can be truncated under the cache: an entry
     * that does not load is a miss, not a failure of the caller.
     */
    public function test_an_entry_that_does_not_parse_is_a_miss(): void
    {
        $this->cache->put('answer', 42);
        $file = CacheFilePath::forEntry($this->cacheDir, 'answer');
        self::assertNotNull($file);
        file_put_contents($file, "<?php return array(\n  'value' => ");

        self::assertNull((new FileCache($this->cacheDir))->get('answer'));
    }

    public function test_an_entry_that_is_not_the_cache_shape_is_a_miss(): void
    {
        $this->cache->put('answer', 42);
        $file = CacheFilePath::forEntry($this->cacheDir, 'answer');
        self::assertNotNull($file);
        file_put_contents($file, "<?php return ['something' => 'else'];");

        self::assertNull((new FileCache($this->cacheDir))->get('answer'));
    }

    public function test_has_returns_false_for_missing_key(): void
    {
        self::assertFalse($this->cache->has('missing'));
    }

    public function test_get_returns_null_for_missing_key(): void
    {
        self::assertNull($this->cache->get('missing'));
    }

    public function test_put_and_get_round_trip(): void
    {
        $this->cache->put('key', 'value');

        self::assertTrue($this->cache->has('key'));
        self::assertSame('value', $this->cache->get('key'));
    }

    public function test_delete_removes_an_existing_cache_file(): void
    {
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0777, true);
        }

        $file = $this->cacheDir . '/some-cache.php';
        file_put_contents($file, '<?php return [];');

        FileCache::delete($file);

        self::assertFileDoesNotExist($file);
    }

    public function test_delete_is_silent_when_the_file_is_absent(): void
    {
        $missing = $this->cacheDir . '/never-created.php';

        // Clearing an already-gone cache file must not emit a PHP warning.
        set_error_handler(static function (int $errno, string $errstr): bool {
            throw new RuntimeException($errstr);
        });

        try {
            FileCache::delete($missing);
            $this->addToAssertionCount(1);
        } finally {
            restore_error_handler();
        }

        self::assertFileDoesNotExist($missing);
    }

    public function test_put_stores_array_value(): void
    {
        $data = ['foo' => 'bar', 'baz' => 42];
        $this->cache->put('arr', $data);

        self::assertSame($data, $this->cache->get('arr'));
    }

    public function test_put_stores_integer_value(): void
    {
        $this->cache->put('int', 99);

        self::assertSame(99, $this->cache->get('int'));
    }

    public function test_put_overwrites_existing_key(): void
    {
        $this->cache->put('key', 'first');
        $this->cache->put('key', 'second');

        self::assertSame('second', $this->cache->get('key'));
    }

    public function test_forget_removes_a_key(): void
    {
        $this->cache->put('key', 'value');
        $this->cache->forget('key');

        self::assertFalse($this->cache->has('key'));
        self::assertNull($this->cache->get('key'));
    }

    public function test_forget_purges_file_on_disk(): void
    {
        $this->cache->put('key', 'value');

        $filesBefore = glob($this->cacheDir . '/*.php') ?: [];
        self::assertCount(1, $filesBefore);

        $this->cache->forget('key');

        $filesAfter = glob($this->cacheDir . '/*.php') ?: [];
        self::assertCount(0, $filesAfter);
    }

    public function test_forget_drops_pending_batch_entry(): void
    {
        $this->cache->beginBatch();
        $this->cache->put('key', 'value');
        $this->cache->forget('key');
        $this->cache->commitBatch();

        self::assertFalse($this->cache->has('key'));

        $fresh = new FileCache($this->cacheDir);
        self::assertFalse($fresh->has('key'));
    }

    public function test_forget_missing_key_is_noop(): void
    {
        $this->cache->forget('nonexistent');

        self::assertFalse($this->cache->has('nonexistent'));
    }

    public function test_clear_removes_all_entries(): void
    {
        $this->cache->put('a', 1);
        $this->cache->put('b', 2);
        $this->cache->clear();

        self::assertFalse($this->cache->has('a'));
        self::assertFalse($this->cache->has('b'));
    }

    public function test_clear_removes_disk_files(): void
    {
        $this->cache->put('a', 1);
        $this->cache->put('b', 2);

        self::assertGreaterThan(0, count(glob($this->cacheDir . '/*.php') ?: []));

        $this->cache->clear();

        self::assertCount(0, glob($this->cacheDir . '/*.php') ?: []);
    }

    public function test_data_persists_across_instances(): void
    {
        $this->cache->put('persisted', 'hello');

        $fresh = new FileCache($this->cacheDir);

        self::assertSame('hello', $fresh->get('persisted'));
    }

    public function test_constructor_creates_directory_when_missing(): void
    {
        $dir = sys_get_temp_dir() . '/gacela-filecache-fresh-' . uniqid('', true);
        self::assertDirectoryDoesNotExist($dir);

        new FileCache($dir);

        self::assertDirectoryExists($dir);
        DirectoryUtil::removeDir($dir);
    }

    public function test_constructor_trims_whitespace_from_directory(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-filecache-trim-' . uniqid('', true);
        $cache = new FileCache('  ' . $dir . '  ');

        self::assertSame($dir, $cache->directory);
        self::assertDirectoryExists($dir);
        DirectoryUtil::removeDir($dir);
    }

    public function test_constructor_collapses_duplicate_separators(): void
    {
        $dir = sys_get_temp_dir() . '/gacela-filecache-dup-' . uniqid('', true);
        $cache = new FileCache($dir . '//nested///deep/');

        self::assertStringNotContainsString('//', $cache->directory);
        self::assertDirectoryExists($cache->directory);
        DirectoryUtil::removeDir($cache->directory);
    }

    public function test_normalize_strips_prefix_when_windows_absolute_path_is_embedded(): void
    {
        // Regression: caller concats getcwd() with an already-absolute
        // `sys_get_temp_dir()` via a POSIX separator on Windows (phel-lang #1459).
        $bogus = 'C:\\demo\\example-app/C:\\Users\\u\\AppData\\Local\\Temp/phel/cache';
        $normalized = $this->invokeNormalize($bogus);

        self::assertStringStartsWith('C:', $normalized);
        self::assertStringNotContainsString('example-app', $normalized);
        self::assertStringNotContainsString('demo', $normalized);
    }

    public function test_normalize_preserves_windows_unc_prefix(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('UNC semantics only apply on Windows.');
        }

        $result = $this->invokeNormalize('\\\\server\\share\\gacela');

        self::assertStringStartsWith('\\\\', $result);
    }

    public function test_a_ttl_past_the_integer_range_means_forever(): void
    {
        $this->cache->put('key', 'eternal', ttl: PHP_INT_MAX);

        self::assertSame('eternal', $this->cache->get('key'));
        self::assertSame('eternal', (new FileCache($this->cacheDir))->get('key'));
    }

    public function test_ttl_zero_means_forever(): void
    {
        $cache = new FileCache($this->cacheDir, defaultTtl: 0);
        $cache->put('key', 'eternal');

        self::assertSame('eternal', $cache->get('key'));
    }

    public function test_explicit_ttl_zero_means_forever(): void
    {
        $this->cache->put('key', 'eternal', ttl: 0);

        self::assertSame('eternal', $this->cache->get('key'));
    }

    public function test_expired_entry_returns_null(): void
    {
        $this->cache->put('short', 'lived', ttl: -1);

        self::assertNull($this->cache->get('short'));
        self::assertFalse($this->cache->has('short'));
    }

    public function test_expired_entry_is_evicted_from_disk(): void
    {
        $this->cache->put('short', 'lived', ttl: -1);

        // Force a fresh instance so the expiry path runs for the on-disk entry.
        $fresh = new FileCache($this->cacheDir);

        self::assertNull($fresh->get('short'));
        self::assertCount(0, glob($this->cacheDir . '/*.php') ?: []);
    }

    public function test_default_ttl_applied_when_put_ttl_is_null(): void
    {
        $cache = new FileCache($this->cacheDir, defaultTtl: -1);
        $cache->put('key', 'val');

        self::assertNull($cache->get('key'));
        self::assertFalse($cache->has('key'));
    }

    public function test_put_level_ttl_overrides_default(): void
    {
        $cache = new FileCache($this->cacheDir, defaultTtl: -1);
        $cache->put('key', 'val', ttl: 0);

        self::assertSame('val', $cache->get('key'));
    }

    public function test_atomic_write_leaves_no_tmp_files(): void
    {
        $this->cache->put('a', 1);
        $this->cache->put('b', 2);
        $this->cache->put('c', 3);

        $leftovers = glob($this->cacheDir . '/*.tmp') ?: [];
        self::assertCount(0, $leftovers, 'no .tmp files should remain after put');
    }

    public function test_written_file_is_always_complete_no_partial_writes(): void
    {
        // Simulate the classic "observer sees a half-written file" risk: after
        // every single put() every PHP file in the directory MUST be a fully
        // valid `<?php return [...]` document. Atomic rename guarantees this.
        for ($i = 0; $i < 10; ++$i) {
            $this->cache->put('k' . $i, ['value' => $i]);

            foreach (glob($this->cacheDir . '/*.php') ?: [] as $file) {
                $payload = require $file;
                self::assertIsArray($payload, "file {$file} must be a full array");
                self::assertArrayHasKey('value', $payload);
                self::assertArrayHasKey('expiresAt', $payload);
            }
        }
    }

    public function test_stats_returns_stats_object(): void
    {
        $stats = $this->cache->stats();

        self::assertInstanceOf(FileCacheStats::class, $stats);
        self::assertSame(0, $stats->entries);
        self::assertSame(0, $stats->bytes);
    }

    public function test_stats_counts_entries(): void
    {
        $this->cache->put('x', 1);
        $this->cache->put('y', 2);

        $stats = $this->cache->stats();

        self::assertSame(2, $stats->entries);
        self::assertGreaterThan(0, $stats->bytes);
    }

    public function test_stats_oldest_and_newest_are_null_when_empty(): void
    {
        $stats = $this->cache->stats();

        self::assertNull($stats->oldestAt);
        self::assertNull($stats->newestAt);
    }

    public function test_stats_tracks_timestamps(): void
    {
        $this->cache->put('first', 'a');
        $this->cache->put('second', 'b');

        $stats = $this->cache->stats();

        self::assertNotNull($stats->oldestAt);
        self::assertNotNull($stats->newestAt);
        self::assertGreaterThanOrEqual($stats->oldestAt, $stats->newestAt);
    }

    public function test_batch_defers_disk_write(): void
    {
        $this->cache->beginBatch();
        $this->cache->put('a', 1);
        $this->cache->put('b', 2);

        self::assertTrue($this->cache->has('a'));
        self::assertSame(1, $this->cache->get('a'));

        $cacheFiles = glob($this->cacheDir . '/*.php') ?: [];
        self::assertCount(0, $cacheFiles, 'no files written during batch');

        $this->cache->commitBatch();

        $cacheFiles = glob($this->cacheDir . '/*.php') ?: [];
        self::assertGreaterThan(0, count($cacheFiles), 'files written after commit');
    }

    public function test_batch_commit_persists_all_entries(): void
    {
        $this->cache->beginBatch();
        $this->cache->put('x', 10);
        $this->cache->put('y', 20);
        $this->cache->commitBatch();

        $fresh = new FileCache($this->cacheDir);

        self::assertSame(10, $fresh->get('x'));
        self::assertSame(20, $fresh->get('y'));
    }

    /**
     * PHP stores `'2024'` as an int array key. It stopped the commit, and every
     * entry after it was lost.
     */
    #[DataProvider('commitPaths')]
    public function test_batch_commit_persists_a_numeric_key_and_the_entries_after_it(bool $lockable): void
    {
        if (!$lockable) {
            mkdir($this->cacheDir . DIRECTORY_SEPARATOR . '.gacela-filecache.lock');
        }

        $this->cache->beginBatch();
        $this->cache->put('2024', 'year');
        $this->cache->put('after', 'kept');
        $this->cache->commitBatch();

        $fresh = new FileCache($this->cacheDir);

        self::assertSame('year', $fresh->get('2024'));
        self::assertSame('kept', $fresh->get('after'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function commitPaths(): iterable
    {
        yield 'under the lock' => [true];
        yield 'without a lock file' => [false];
    }

    /**
     * A deploy script or a test empties `var/cache` while the process runs. The
     * directory counted as usable, was never created again, and no entry
     * reached the disk after that.
     */
    public function test_a_directory_removed_while_the_process_runs_is_created_again(): void
    {
        $this->cache->put('before', 1);
        DirectoryUtil::removeDir($this->cacheDir);

        $this->cache->put('after', 2);
        self::assertSame(2, (new FileCache($this->cacheDir))->get('after'));

        DirectoryUtil::removeDir($this->cacheDir);
        new FileCache($this->cacheDir);
        self::assertDirectoryExists($this->cacheDir);
    }

    /**
     * The way back can be blocked for a moment. Remembering that would keep
     * every later entry of this process off the disk.
     */
    public function test_a_directory_that_cannot_come_back_yet_is_tried_again(): void
    {
        $this->cache->put('before', 1);
        DirectoryUtil::removeDir($this->cacheDir);
        file_put_contents($this->cacheDir, 'in the way');

        $this->cache->put('lost', 2);
        self::assertTrue($this->cache->isPersistent());

        unlink($this->cacheDir);
        $this->cache->put('after', 3);
        self::assertSame(3, (new FileCache($this->cacheDir))->get('after'));
    }

    public function test_commit_without_begin_is_noop(): void
    {
        $this->cache->put('key', 'val');

        $files = glob($this->cacheDir . '/*.php') ?: [];
        self::assertGreaterThan(0, count($files));
        $sizeBefore = filesize($files[0]);

        $this->cache->commitBatch();

        clearstatcache();
        self::assertSame($sizeBefore, filesize($files[0]));
    }

    public function test_commit_with_empty_pending_writes_nothing(): void
    {
        $this->cache->beginBatch();
        $this->cache->commitBatch();

        self::assertCount(0, glob($this->cacheDir . '/*.php') ?: []);
        self::assertSame(
            ['.', '..'],
            scandir($this->cacheDir) ?: [],
            'an empty batch must not even open the index lock file',
        );
    }

    public function test_batch_leaves_no_tmp_files(): void
    {
        $this->cache->beginBatch();
        for ($i = 0; $i < 50; ++$i) {
            $this->cache->put('key' . $i, $i);
        }

        $this->cache->commitBatch();

        $leftovers = glob($this->cacheDir . '/*.tmp') ?: [];
        self::assertCount(0, $leftovers);
    }

    public function test_write_atomically_writes_any_var_exportable_payload(): void
    {
        $path = $this->cacheDir . '/plain.php';
        FileCache::writeAtomically($path, ['a' => 1, 'b' => [2, 3]]);

        self::assertFileExists($path);
        self::assertSame(['a' => 1, 'b' => [2, 3]], require $path);
    }

    public function test_write_contents_atomically_writes_raw_content_verbatim(): void
    {
        $path = $this->cacheDir . '/report.txt';
        $content = "<?php\n// compiled\nnamespace Acme;\n";

        self::assertTrue(FileCache::writeContentsAtomically($path, $content));
        self::assertFileExists($path);
        self::assertSame($content, file_get_contents($path));
    }

    public function test_write_contents_atomically_leaves_no_tmp_files_behind(): void
    {
        FileCache::writeContentsAtomically($this->cacheDir . '/raw.php', 'hello');

        $leftovers = glob($this->cacheDir . '/*.tmp') ?: [];
        self::assertCount(0, $leftovers);
    }

    public function test_default_ttl_is_zero_so_entries_never_expire_on_disk(): void
    {
        self::assertSame(0, $this->cache->defaultTtl);

        $this->cache->put('key', 'value');

        $files = glob($this->cacheDir . '/*.php') ?: [];
        self::assertCount(1, $files);

        $entry = require $files[0];
        self::assertNull($entry['expiresAt']);
    }

    public function test_put_after_commit_batch_writes_directly_to_disk(): void
    {
        $this->cache->beginBatch();
        $this->cache->put('a', 1);
        $this->cache->commitBatch();

        $this->cache->put('b', 2);

        $fresh = new FileCache($this->cacheDir);
        self::assertSame(2, $fresh->get('b'));
    }

    public function test_commit_batch_creates_index_lock_file_inside_cache_directory(): void
    {
        $this->cache->beginBatch();
        $this->cache->put('a', 1);
        $this->cache->commitBatch();

        self::assertFileExists($this->cacheDir . DIRECTORY_SEPARATOR . '.gacela-filecache.lock');
    }

    public function test_commit_batch_falls_back_to_direct_writes_when_lock_file_unavailable(): void
    {
        // Occupying the lock path with a directory makes fopen() fail, forcing
        // the lock-less fallback, which must still persist every entry.
        mkdir($this->cacheDir . DIRECTORY_SEPARATOR . '.gacela-filecache.lock');

        $this->cache->beginBatch();
        $this->cache->put('a', 1);
        $this->cache->put('b', 2);
        $this->cache->commitBatch();

        $fresh = new FileCache($this->cacheDir);
        self::assertSame(1, $fresh->get('a'));
        self::assertSame(2, $fresh->get('b'));
    }

    public function test_stats_aggregates_bytes_and_timestamps_across_files(): void
    {
        $base = time() - 1_000;
        $files = [
            'a' => ['12345', $base],           // oldest
            'b' => ['1234567', $base + 900],   // newest
            'c' => ['12345678901', $base + 500],
        ];
        foreach ($files as $name => [$content, $mtime]) {
            $path = CacheFilePath::forEntry($this->cacheDir, $name);
            self::assertNotNull($path);
            file_put_contents($path, $content);
            touch($path, $mtime);
        }

        $stats = $this->cache->stats();

        self::assertSame(3, $stats->entries);
        self::assertSame(5 + 7 + 11, $stats->bytes);
        self::assertSame($base, $stats->oldestAt);
        self::assertSame($base + 900, $stats->newestAt);
    }

    public function test_write_contents_atomically_stages_tmp_next_to_target_not_in_cwd(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('Requires a non-writable cwd, which root can always write to.');
        }

        $unwritableCwd = $this->cacheDir . '/no-write-cwd';
        mkdir($unwritableCwd, 0555);
        $cwd = (string) getcwd();
        chdir($unwritableCwd);

        try {
            $ok = FileCache::writeContentsAtomically($this->cacheDir . '/staged.php', 'payload');
        } finally {
            chdir($cwd);
            chmod($unwritableCwd, 0755);
        }

        self::assertTrue($ok);
        self::assertSame('payload', file_get_contents($this->cacheDir . '/staged.php'));
    }

    public function test_write_contents_atomically_returns_false_when_file_write_fails(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('chmod() cannot revoke directory write permission on Windows.');
        }

        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('Requires a non-writable directory, which root can always write to.');
        }

        // Warm the writability memo while the directory is writable, then
        // revoke write permission so the actual file write fails.
        $dir = $this->cacheDir . '/revoked';
        mkdir($dir);
        self::assertTrue(FileCache::writeContentsAtomically($dir . '/warm.php', 'warm'));
        chmod($dir, 0555);

        try {
            self::assertFalse(FileCache::writeContentsAtomically($dir . '/fail.php', 'data'));
        } finally {
            chmod($dir, 0755);
        }
    }

    public function test_write_contents_atomically_returns_false_when_rename_fails(): void
    {
        // Renaming onto an existing directory fails after the tmp stage succeeded.
        $target = $this->cacheDir . '/occupied';
        mkdir($target);

        self::assertFalse(FileCache::writeContentsAtomically($target, 'data'));
        self::assertCount(0, glob($this->cacheDir . '/*.tmp') ?: []);
    }

    public function test_expired_memory_entry_is_evicted_from_disk_too(): void
    {
        $this->cache->put('short', 'lived', ttl: -1);

        // The same instance holds the entry in memory: expiry via the memory
        // path must also remove the stale file on disk.
        self::assertNull($this->cache->get('short'));
        self::assertCount(0, glob($this->cacheDir . '/*.php') ?: []);
    }

    public function test_entry_expiring_exactly_now_is_already_expired(): void
    {
        // Retry when the clock ticks between write and read, so the
        // boundary (expiresAt === now) is what actually gets asserted.
        do {
            $now = time();
            $file = $this->cacheDir . '/' . sha1('edge') . '.php';
            file_put_contents(
                $file,
                '<?php return ' . var_export(['value' => 'v', 'expiresAt' => $now], true) . ';',
            );
            $fresh = new FileCache($this->cacheDir);
            $hasEntry = $fresh->has('edge');
        } while (time() !== $now);

        self::assertFalse($hasEntry);
    }

    public function test_normalize_keeps_single_embedded_drive_reference_intact(): void
    {
        $expected = DIRECTORY_SEPARATOR . 'foo' . DIRECTORY_SEPARATOR . 'C:' . DIRECTORY_SEPARATOR . 'bar';

        self::assertSame($expected, $this->invokeNormalize('/foo/C:/bar'));
    }

    public function test_normalize_folds_backslashes_to_directory_separator(): void
    {
        $expected = 'a' . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'c';

        self::assertSame($expected, $this->invokeNormalize('a\\b\\c'));
    }

    public function test_normalize_trims_trailing_separators(): void
    {
        $expected = DIRECTORY_SEPARATOR . 'foo' . DIRECTORY_SEPARATOR . 'bar';

        self::assertSame($expected, $this->invokeNormalize('/foo/bar///'));
    }

    private function invokeNormalize(string $dir): string
    {
        $method = new ReflectionMethod(FileCache::class, 'normalizeDirectory');
        $instance = (new ReflectionClass(FileCache::class))->newInstanceWithoutConstructor();

        return (string) $method->invoke($instance, $dir);
    }
}
