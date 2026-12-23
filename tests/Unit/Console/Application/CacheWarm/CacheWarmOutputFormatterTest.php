<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Application\CacheWarm;

use Gacela\Console\Application\CacheWarm\CacheWarmOutputFormatter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

use function implode;
use function str_repeat;

use const PHP_EOL;

/**
 * Every method here is a pure "what does cache:warm print" contract, so each
 * one is asserted against its full, exact output: a dropped line or a blank
 * line that stops being written is a visible regression in the command.
 */
final class CacheWarmOutputFormatterTest extends TestCase
{
    private const SEPARATOR_WIDTH = 60;

    private BufferedOutput $output;

    private CacheWarmOutputFormatter $formatter;

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
        $this->formatter = new CacheWarmOutputFormatter($this->output);
    }

    public function test_header_frames_the_banner_with_blank_lines(): void
    {
        $this->formatter->writeHeader();

        self::assertSame(
            $this->lines('', 'Warming Gacela cache...', str_repeat('=', self::SEPARATOR_WIDTH), ''),
            $this->output->fetch(),
        );
    }

    public function test_cache_cleared_is_followed_by_a_blank_line(): void
    {
        $this->formatter->writeCacheCleared();

        self::assertSame($this->lines('Cleared existing cache', ''), $this->output->fetch());
    }

    public function test_module_discovery_warning_surfaces_the_underlying_error(): void
    {
        $this->formatter->writeModuleDiscoveryWarning('composer.json is not readable');

        self::assertSame(
            $this->lines('Warning: Some modules could not be discovered due to errors', '  Error: composer.json is not readable'),
            $this->output->fetch(),
        );
    }

    public function test_membership_problems_are_listed_one_per_line(): void
    {
        $this->formatter->writeMembershipProblems(['A::on() has no event', 'B::on() is abstract']);

        self::assertSame(
            $this->lines('Warning: the membership cache was not written:', '  A::on() has no event', '  B::on() is abstract', ''),
            $this->output->fetch(),
        );
    }

    public function test_modules_found_reports_the_count(): void
    {
        $this->formatter->writeModulesFound(['a', 'b', 'c']);

        self::assertSame($this->lines('Found 3 modules', ''), $this->output->fetch());
    }

    public function test_one_module_found_is_singular(): void
    {
        $this->formatter->writeModulesFound(['a']);

        self::assertSame($this->lines('Found 1 module', ''), $this->output->fetch());
    }

    public function test_module_name_is_prefixed_with_processing(): void
    {
        $this->formatter->writeModuleName('Foo');

        self::assertSame($this->lines('Processing: Foo'), $this->output->fetch());
    }

    public function test_resolved_class_is_reported_with_its_type(): void
    {
        $this->formatter->writeClassResolved('Factory', 'App\\Foo\\FooFactory');

        self::assertSame($this->lines('  ✓ Resolved Factory: App\\Foo\\FooFactory'), $this->output->fetch());
    }

    public function test_skipped_class_explains_why_it_was_skipped(): void
    {
        $this->formatter->writeClassSkipped('Config', 'App\\Foo\\FooConfig');

        self::assertSame(
            $this->lines('  ⚠ Skipped Config: App\\Foo\\FooConfig (class not found)'),
            $this->output->fetch(),
        );
    }

    public function test_failed_class_includes_the_error_message(): void
    {
        $this->formatter->writeClassFailed('Provider', 'App\\Foo\\FooProvider', 'cannot construct');

        self::assertSame(
            $this->lines('  ✗ Failed Provider: App\\Foo\\FooProvider (cannot construct)'),
            $this->output->fetch(),
        );
    }

    public function test_empty_line_writes_exactly_one_newline(): void
    {
        $this->formatter->writeEmptyLine();

        self::assertSame(PHP_EOL, $this->output->fetch());
    }

    public function test_summary_lists_every_counter(): void
    {
        $this->formatter->writeSummary(3, 7, 2, 1, '0.123 seconds', '1.00 KB');

        self::assertSame(
            $this->lines(str_repeat('=', self::SEPARATOR_WIDTH), 'Cache warming complete!', '', 'Modules processed: 3', 'Classes resolved: 7', 'Classes skipped: 2', 'Classes failed: 1', 'Time taken: 0.123 seconds', 'Memory used: 1.00 KB', ''),
            $this->output->fetch(),
        );
    }

    public function test_cache_info_shows_the_file_and_its_size(): void
    {
        $this->formatter->writeCacheInfo('/tmp/gacela/class-name-cache.php', '1.00 KB');

        self::assertSame(
            $this->lines('Cache file: /tmp/gacela/class-name-cache.php', 'Cache size: 1.00 KB', ''),
            $this->output->fetch(),
        );
    }

    public function test_a_skipped_membership_cache_says_file_caching_is_disabled(): void
    {
        $this->formatter->writePluginMembershipSkipped();

        self::assertSame(
            $this->lines('Membership cache: not written, file caching is disabled', ''),
            $this->output->fetch(),
        );
    }

    public function test_a_skipped_merged_config_cache_says_why_and_what_follows(): void
    {
        $this->formatter->writeMergedConfigCacheSkipped();

        self::assertSame(
            $this->lines('Merged config cache: not written. Either a config source changed this second (the next bootstrap writes it), a value cannot be cached (a closure, or an object without __set_state()), or the cache directory is not writable.', ''),
            $this->output->fetch(),
        );
    }

    public function test_merged_config_cache_info_shows_the_file_and_its_size(): void
    {
        $this->formatter->writeMergedConfigCacheInfo('/tmp/gacela/merged-config.php', '2.00 KB');

        self::assertSame(
            $this->lines('Merged config cache: /tmp/gacela/merged-config.php', 'Merged config size: 2.00 KB', ''),
            $this->output->fetch(),
        );
    }

    public function test_cache_warning_with_file_caching_enabled_does_not_blame_the_configuration(): void
    {
        $this->formatter->writeCacheWarning(cacheEnabled: true);

        self::assertSame($this->lines('Warning: Cache file was not created.', ''), $this->output->fetch());
    }

    public function test_cache_warning_explains_how_to_enable_file_caching(): void
    {
        $this->formatter->writeCacheWarning(cacheEnabled: false);

        self::assertSame(
            $this->lines('Warning: Cache file was not created: file caching is disabled.', 'Enable file caching in your gacela.php configuration:', '  $config->enableFileCache();', ''),
            $this->output->fetch(),
        );
    }

    private function lines(string ...$lines): string
    {
        return implode(PHP_EOL, $lines) . PHP_EOL;
    }
}
