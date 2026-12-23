<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function is_readable;
use function is_writable;
use function preg_match_all;
use function preg_replace;
use function realpath;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr_replace;

/**
 * Points the project's `AGENTS.md` at the guide Gacela ships for coding agents.
 *
 * A pointer rather than a copy: the guide lives in the installed package, so it
 * always describes the version the project runs, and upgrading Gacela updates
 * it with nothing to regenerate. The block sits between markers, so running
 * the command again rewrites only that block and nothing the project wrote.
 */
final class AgentsInstallCommand extends Command
{
    private const FILENAME = 'AGENTS.md';

    /**
     * An agent that has a file of its own reads that one and not the shared
     * one, so a project with such a file needs the block there too. Each may
     * belong to somebody else, a template or a link: none of them stops the
     * command.
     */
    private const READ_INSTEAD = ['CLAUDE.md', '.claude/CLAUDE.md', 'CLAUDE.local.md'];

    private const START = '<!-- gacela:start -->';

    private const END = '<!-- gacela:end -->';

    private const BLOCK = <<<'MD'
        <!-- gacela:start -->
        ## Gacela

        This project is split into Gacela modules. Before changing PHP code, read `vendor/gacela-project/gacela/resources/agents/gacela.md` and follow it. Check your work with `vendor/bin/gacela doctor --only-problems`. (Written by `vendor/bin/gacela agents:install`.)
        <!-- gacela:end -->
        MD;

    public function __construct(
        private readonly string $appRootDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('agents:install')
            ->setDescription("Point the project's AGENTS.md at the Gacela guide for coding agents");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = $this->appRootDir . DIRECTORY_SEPARATOR . self::FILENAME;
        $current = is_file($target) ? file_get_contents($target) : null;

        // Read as empty, an unreadable file would be overwritten by the block.
        if ($current === false) {
            throw new RuntimeException(sprintf('File "%s" exists and could not be read', $target));
        }

        $next = $this->withBlock($current);
        if ($next !== $current && file_put_contents($target, $next) === false) {
            throw new RuntimeException(sprintf('File "%s" was not written', $target));
        }

        $output->writeln(match (true) {
            $next === $current => sprintf('<fg=green>✓</> %s already points at the Gacela guide', self::FILENAME),
            $current === null => sprintf('<fg=green>✓</> Created %s', $target),
            default => sprintf('<fg=green>✓</> Updated %s', $target),
        });

        foreach (self::READ_INSTEAD as $filename) {
            $target = $this->appRootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $filename);
            if (is_file($target)) {
                $output->writeln($this->addTo($filename, $target));
            }
        }

        return self::SUCCESS;
    }

    private function addTo(string $filename, string $target): string
    {
        $root = realpath($this->appRootDir);
        if ($root === false || !str_starts_with((string) realpath($target), $root . DIRECTORY_SEPARATOR)) {
            return sprintf('<comment>!</comment> %s is a link to a file outside the project, and was left alone', $filename);
        }

        $current = is_readable($target) ? file_get_contents($target) : false;
        if ($current === false) {
            return sprintf('<comment>!</comment> %s could not be read, and was left alone', $filename);
        }

        if (!str_contains($current, self::START) && $this->importsTheSharedFile($current, dirname($target))) {
            return sprintf('<fg=green>✓</> %s imports %s', $filename, self::FILENAME);
        }

        $next = $this->withBlock($current);
        if ($next === $current) {
            return sprintf('<fg=green>✓</> %s already points at the Gacela guide', $filename);
        }

        return is_writable($target) && file_put_contents($target, $next) !== false
            ? sprintf('<fg=green>✓</> Updated %s', $target)
            : sprintf('<comment>!</comment> %s cannot be written: copy the block from %s', $filename, self::FILENAME);
    }

    /**
     * An import is a path after an `@`, seen from the file that holds it, and
     * `.claude/AGENTS.md` or the one of a monorepo root is another file. Inside
     * code it is only text.
     */
    private function importsTheSharedFile(string $contents, string $directory): bool
    {
        $prose = (string) preg_replace('/^(```|~~~).*?^\1/ms', '', $contents);
        preg_match_all('/(?<![\w`])@([^\s`]+)/', $prose, $imports);

        $shared = realpath($this->appRootDir . DIRECTORY_SEPARATOR . self::FILENAME);
        foreach ($imports[1] as $path) {
            if (realpath($directory . DIRECTORY_SEPARATOR . rtrim($path, '.,;:)')) === $shared) {
                return true;
            }
        }

        return false;
    }

    private function withBlock(?string $current): string
    {
        if ($current === null || rtrim($current) === '') {
            return self::BLOCK . "\n";
        }

        $newLine = str_contains($current, "\r\n") ? "\r\n" : "\n";
        $block = str_replace("\n", $newLine, self::BLOCK);

        $start = strpos($current, self::START);
        $end = $start === false ? false : strpos($current, self::END, $start + strlen(self::START));
        if ($start === false || $end === false) {
            return rtrim($current) . $newLine . $newLine . $block . $newLine;
        }

        // Earlier starts are stray when another start appears before the end.
        while (($next = strpos($current, self::START, $start + strlen(self::START))) !== false && $next < $end) {
            $start = $next;
        }

        return substr_replace($current, $block, $start, $end + strlen(self::END) - $start);
    }
}
