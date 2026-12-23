<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\AgentsInstall;

use Gacela\Console\Infrastructure\Command\AgentsInstallCommand;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function bin2hex;
use function chmod;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function is_readable;
use function is_writable;
use function mkdir;
use function random_bytes;
use function rmdir;
use function rtrim;
use function substr_count;
use function symlink;
use function sys_get_temp_dir;
use function unlink;

final class AgentsInstallCommandTest extends TestCase
{
    private string $appRoot = '';

    protected function setUp(): void
    {
        $this->appRoot = sys_get_temp_dir() . '/gacela-agents-test-' . bin2hex(random_bytes(4));
        mkdir($this->appRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        self::assertStringStartsWith(sys_get_temp_dir() . '/gacela-agents-test-', $this->appRoot);

        foreach (['AGENTS.md', 'CLAUDE.md', '.claude/CLAUDE.md', 'CLAUDE.local.md'] as $file) {
            if (is_file($this->appRoot . '/' . $file)) {
                chmod($this->appRoot . '/' . $file, 0o644);
                unlink($this->appRoot . '/' . $file);
            }
        }

        if (is_dir($this->appRoot . '/.claude')) {
            rmdir($this->appRoot . '/.claude');
        }

        rmdir($this->appRoot);
    }

    public function test_it_creates_agents_md_pointing_at_the_shipped_guide(): void
    {
        $tester = $this->install();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Created', $tester->getDisplay());
        self::assertStringContainsString('vendor/gacela-project/gacela/resources/agents/gacela.md', $this->agents());
    }

    public function test_the_guide_it_points_at_ships_with_the_package(): void
    {
        self::assertFileExists(__DIR__ . '/../../../../resources/agents/gacela.md');
    }

    public function test_it_appends_to_an_agents_md_the_project_wrote(): void
    {
        file_put_contents($this->agentsFile(), "# Our rules\n\nUse tabs.\n");

        $this->install();

        self::assertStringStartsWith("# Our rules\n\nUse tabs.\n\n<!-- gacela:start -->", $this->agents());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        file_put_contents($this->agentsFile(), "# Our rules\n");
        $this->install();
        $first = $this->agents();

        $tester = $this->install();

        self::assertSame($first, $this->agents());
        self::assertStringContainsString('already points at the Gacela guide', $tester->getDisplay());
        self::assertSame(1, substr_count($this->agents(), '<!-- gacela:start -->'));
    }

    /**
     * An older block is replaced in place, and what surrounds it is the
     * project's, so it is left exactly as it was.
     */
    public function test_it_replaces_its_own_block_and_nothing_around_it(): void
    {
        file_put_contents($this->agentsFile(), "Before.\n\n<!-- gacela:start -->\nold text\n<!-- gacela:end -->\n\nAfter.\n");

        $tester = $this->install();

        self::assertStringContainsString('Updated', $tester->getDisplay());
        self::assertStringStartsWith("Before.\n\n<!-- gacela:start -->\n## Gacela", $this->agents());
        self::assertStringEndsWith("<!-- gacela:end -->\n\nAfter.\n", $this->agents());
        self::assertStringNotContainsString('old text', $this->agents());
    }

    public function test_an_empty_agents_md_gets_the_block_alone(): void
    {
        file_put_contents($this->agentsFile(), "\n");

        $this->install();

        self::assertStringStartsWith('<!-- gacela:start -->', $this->agents());
    }

    /**
     * Markers left by hand out of order are not a block. The command adds its
     * own, and the next run replaces only that one, never the text between a
     * stray marker and its block.
     */
    public function test_stray_markers_never_make_it_rewrite_the_projects_text(): void
    {
        file_put_contents($this->agentsFile(), "<!-- gacela:end -->\nOur text.\n<!-- gacela:start -->\nMore of ours.\n");

        $this->install();
        $this->install();

        self::assertStringStartsWith("<!-- gacela:end -->\nOur text.\n<!-- gacela:start -->\nMore of ours.\n\n<!-- gacela:start -->\n## Gacela", $this->agents());
    }

    public function test_a_long_block_is_replaced_once_and_the_projects_text_is_preserved(): void
    {
        $after = str_repeat("The project keeps this text.\n", 4000);
        file_put_contents($this->agentsFile(), "Before.\n<!-- gacela:start -->\n" . str_repeat('x', 100000) . "\n<!-- gacela:end -->\n" . $after);

        $this->install();
        $first = $this->agents();
        $tester = $this->install();

        self::assertSame($first, $this->agents());
        self::assertStringStartsWith("Before.\n<!-- gacela:start -->\n## Gacela", $first);
        self::assertStringEndsWith($after, $first);
        self::assertSame(1, substr_count($first, '<!-- gacela:end -->'));
        self::assertStringContainsString('already points at the Gacela guide', $tester->getDisplay());
    }

    public function test_a_long_stray_marker_gets_one_block_across_repeated_runs(): void
    {
        $project = "<!-- gacela:start -->\n" . str_repeat("The project keeps this text.\n", 4000);
        file_put_contents($this->agentsFile(), $project);

        $this->install();
        $first = $this->agents();
        $this->install();
        $tester = $this->install();

        self::assertSame($first, $this->agents());
        self::assertStringStartsWith($project . "\n<!-- gacela:start -->", $first);
        self::assertSame(1, substr_count($first, '<!-- gacela:end -->'));
        self::assertStringContainsString('already points at the Gacela guide', $tester->getDisplay());
    }

    public function test_a_stray_start_before_a_valid_block_leaves_intervening_text_alone(): void
    {
        $project = "<!-- gacela:start -->\nOur text stays here.\n";
        file_put_contents($this->agentsFile(), $project . "<!-- gacela:start -->\nold block\n<!-- gacela:end -->\nAfter.\n");

        $this->install();
        $first = $this->agents();
        $tester = $this->install();

        self::assertSame($first, $this->agents());
        self::assertStringStartsWith($project . "<!-- gacela:start -->\n## Gacela", $first);
        self::assertStringEndsWith("<!-- gacela:end -->\nAfter.\n", $first);
        self::assertStringNotContainsString('old block', $first);
        self::assertSame(1, substr_count($first, '<!-- gacela:end -->'));
        self::assertStringContainsString('already points at the Gacela guide', $tester->getDisplay());
    }

    /**
     * The agent that has this file does not read AGENTS.md beside it.
     */
    #[TestWith(['CLAUDE.md'])]
    #[TestWith(['.claude/CLAUDE.md'])]
    #[TestWith(['CLAUDE.local.md'])]
    public function test_a_file_that_is_read_instead_gets_the_block_too(string $file): void
    {
        $path = $this->write($file, "# Our rules\n");

        $this->install();
        $first = (string) file_get_contents($path);
        $tester = $this->install();

        self::assertStringStartsWith("# Our rules\n\n<!-- gacela:start -->\n## Gacela", $first);
        self::assertStringContainsString('<!-- gacela:start -->', $this->agents());
        self::assertStringEqualsFile($path, $first);
        self::assertStringContainsString($file . ' already points at the Gacela guide', $tester->getDisplay());
    }

    #[TestWith(['CLAUDE.md', "@AGENTS.md\n"])]
    #[TestWith(['CLAUDE.md', "- For the shared rules see @./AGENTS.md.\n"])]
    #[TestWith(['.claude/CLAUDE.md', "# Ours\n@../AGENTS.md\n"])]
    public function test_a_file_that_imports_agents_md_is_left_alone(string $file, string $contents): void
    {
        $path = $this->write($file, $contents);

        $tester = $this->install();

        self::assertStringEqualsFile($path, $contents);
        self::assertStringContainsString($file . ' imports AGENTS.md', $tester->getDisplay());
    }

    /**
     * The name in a sentence, the import of another file with that name, and an
     * import shown as code bring no block in.
     */
    #[TestWith(['CLAUDE.md', "Other tools read docs/AGENTS.md.\n"])]
    #[TestWith(['CLAUDE.md', "@../AGENTS.md\n"], 'the one above the project')]
    #[TestWith(['.claude/CLAUDE.md', "@AGENTS.md\n"], 'the one in .claude')]
    #[TestWith(['CLAUDE.md', "```\n@AGENTS.md\n```\n"], 'in a block of code')]
    #[TestWith(['CLAUDE.md', "Write `@AGENTS.md` to import it.\n"], 'in a line of code')]
    public function test_a_file_that_does_not_import_agents_md_gets_the_block(string $file, string $contents): void
    {
        $path = $this->write($file, $contents);

        $this->install();

        self::assertStringContainsString('<!-- gacela:start -->', (string) file_get_contents($path));
    }

    public function test_a_block_that_is_there_is_refreshed_whatever_surrounds_it(): void
    {
        $path = $this->write('CLAUDE.md', "@AGENTS.md\n<!-- gacela:start -->\nold text\n<!-- gacela:end -->\n");

        $this->install();

        self::assertStringNotContainsString('old text', (string) file_get_contents($path));
    }

    /**
     * It may be generated, or belong to somebody else.
     */
    public function test_a_file_that_cannot_be_written_does_not_stop_the_command(): void
    {
        $path = $this->write('CLAUDE.md', "# Ours\n");
        chmod($path, 0o444);
        if (is_writable($path)) {
            self::markTestSkipped('This user writes to read-only files.');
        }

        $this->write('.claude/CLAUDE.md', "# Ours\n");

        $tester = $this->install();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('CLAUDE.md cannot be written: copy the block from AGENTS.md', $tester->getDisplay());
        self::assertStringEqualsFile($path, "# Ours\n");
        self::assertStringContainsString('<!-- gacela:start -->', (string) file_get_contents($this->appRoot . '/.claude/CLAUDE.md'));
    }

    public function test_a_file_that_cannot_be_read_does_not_stop_the_command(): void
    {
        $path = $this->write('CLAUDE.md', "# Ours\n");
        chmod($path, 0);
        if (is_readable($path)) {
            self::markTestSkipped('This user reads every file.');
        }

        $this->write('.claude/CLAUDE.md', "# Ours\n");

        $tester = $this->install();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('CLAUDE.md could not be read, and was left alone', $tester->getDisplay());
        self::assertStringContainsString('<!-- gacela:start -->', (string) file_get_contents($this->appRoot . '/.claude/CLAUDE.md'));
    }

    #[RequiresOperatingSystem('Darwin|Linux')]
    public function test_a_link_out_of_the_project_is_left_alone(): void
    {
        $shared = $this->appRoot . '-shared.md';
        file_put_contents($shared, "# For every repository\n");
        symlink($shared, $this->appRoot . '/CLAUDE.md');

        try {
            $tester = $this->install();

            self::assertStringEqualsFile($shared, "# For every repository\n");
            self::assertStringContainsString('CLAUDE.md is a link to a file outside the project', $tester->getDisplay());
        } finally {
            unlink($shared);
            unlink($this->appRoot . '/CLAUDE.md');
        }
    }

    public function test_the_block_takes_the_line_endings_of_the_file(): void
    {
        $path = $this->write('CLAUDE.md', "# Ours\r\n");

        $this->install();
        $first = (string) file_get_contents($path);
        $this->install();

        self::assertSame(substr_count($first, "\n"), substr_count($first, "\r\n"));
        self::assertStringEqualsFile($path, $first);
    }

    public function test_the_docs_show_the_block_it_writes(): void
    {
        $this->install();

        self::assertStringContainsString(rtrim($this->agents()), (string) file_get_contents(__DIR__ . '/../../../../docs/coding-agents.md'));
    }

    public function test_it_creates_no_other_file_than_agents_md(): void
    {
        $this->install();

        self::assertFileDoesNotExist($this->appRoot . '/CLAUDE.md');
        self::assertDirectoryDoesNotExist($this->appRoot . '/.claude');
    }

    private function write(string $file, string $contents): string
    {
        $path = $this->appRoot . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path));
        }

        file_put_contents($path, $contents);

        return $path;
    }

    private function install(): CommandTester
    {
        $tester = new CommandTester(new AgentsInstallCommand($this->appRoot));
        $tester->execute([]);

        return $tester;
    }

    private function agentsFile(): string
    {
        return $this->appRoot . '/AGENTS.md';
    }

    private function agents(): string
    {
        return (string) file_get_contents($this->agentsFile());
    }
}
