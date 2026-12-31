<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Composer\Autoload\ClassLoader;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeFile;
use Gacela\Console\Domain\FileContent\FileContentGeneratorInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function count;
use function implode;
use function pathinfo;
use function sprintf;
use function str_repeat;
use function str_replace;

use const PATHINFO_FILENAME;

/**
 * Renders the shared "section" banner used across the Gacela console commands,
 * keeping the width and styling defined in a single place.
 *
 * @psalm-import-type PlannedFile from FileContentGeneratorInterface
 */
final class ConsoleSection
{
    private const WIDTH = 60;

    public static function title(OutputInterface $output, string $title): void
    {
        $output->writeln('');
        $output->writeln(sprintf('<info>%s</info>', $title));
        self::separator($output);
        $output->writeln('');
    }

    public static function separator(OutputInterface $output): void
    {
        $output->writeln(sprintf('<info>%s</info>', str_repeat('=', self::WIDTH)));
    }

    /**
     * Why a module listing found nothing, in the same words for every command.
     *
     * Discovery accepts a class that descends from `AbstractFacade`, whatever its
     * suffix, and looks for it by the name of its file. A Facade whose namespace
     * composer cannot map is skipped without an error, so the message names that.
     *
     * It also names the scanned paths, because `appModulePaths` may leave the module
     * out, and separately the configured entries that are not directories.
     *
     * @param list<string> $scannedPaths
     * @param list<string> $unscannedPaths configured entries that are not directories
     * @param string $suggestions what {@see ModuleSuggestions} answered for the filter
     * @param list<UndiscoveredFacadeFile> $undiscovered the files named like a Facade, asked for without a filter
     */
    public static function noModulesFound(
        OutputInterface $output,
        string $filter,
        string $indent = '',
        array $scannedPaths = [],
        array $unscannedPaths = [],
        string $suggestions = '',
        array $undiscovered = [],
    ): void {
        if ($filter !== '') {
            $output->writeln(sprintf('%s<comment>No modules match filter "%s".</comment>', $indent, $filter));
            if ($suggestions !== '') {
                $output->writeln($indent . str_replace("\n", "\n" . $indent, $suggestions));
            }

            self::writeScannedPaths($output, $indent, $scannedPaths, $unscannedPaths);

            return;
        }

        $output->writeln(sprintf('%s<comment>No modules found.</comment>', $indent));
        self::writeScannedPaths($output, $indent, $scannedPaths, $unscannedPaths);

        $explained = array_filter($undiscovered, static fn (UndiscoveredFacadeFile $facade): bool => $facade->isExplained());
        foreach ($explained as $facade) {
            $output->writeln(sprintf('%s<fg=red>✗</> %s', $indent, $facade->describe()));
        }

        if ($explained !== []) {
            return;
        }

        $output->writeln(sprintf(
            '%sA module is found by its Facade: a class extending AbstractFacade, named after the file that'
            . ' declares it, and autoloadable. The suffix is not what decides it.'
            . ' If the files are there, check the psr-4 mapping in composer.json, then run `composer dump-autoload`.',
            $indent,
        ));
    }

    /**
     * Said only when it is true: a mapping added by hand to composer.json has no
     * effect until Composer writes its autoloader again.
     */
    public static function autoloadHint(OutputInterface $output, string $namespace, string $writtenPath): void
    {
        $className = $namespace . '\\' . pathinfo($writtenPath, PATHINFO_FILENAME);

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            if ($loader->findFile($className) !== false) {
                return;
            }
        }

        $output->writeln(sprintf('<comment>Composer cannot load %s yet. Run: composer dump-autoload</comment>', $className));
    }

    /**
     * What a `--dry-run` would write. "would replace" is said apart from "would
     * create", because it loses what is in the file.
     *
     * @param list<PlannedFile> $planned
     */
    public static function plannedFiles(OutputInterface $output, array $planned): void
    {
        foreach ($planned as $file) {
            $output->writeln($file['exists']
                ? sprintf("> Would <fg=yellow>replace</> '%s'", $file['path'])
                : sprintf("> Would create '%s'", $file['path']));
        }

        $output->writeln(sprintf(
            '<comment>Dry run: nothing was written (%d file%s).</comment>',
            count($planned),
            count($planned) === 1 ? '' : 's',
        ));
    }

    public static function unusablePathSegment(OutputInterface $output, string $path, string $segment): void
    {
        $output->writeln(sprintf(
            '<error>"%s" cannot be part of a module path: "%s" is not a valid PHP name.</error>',
            $path,
            $segment,
        ));
        $output->writeln('Every segment becomes a namespace and a class name -- use <comment>UserProfile</comment>, not <comment>user-profile</comment>; separate segments with / or \\.');
    }

    public static function clashWithABaseClass(OutputInterface $output, string $path, string $baseClass): void
    {
        $output->writeln(sprintf(
            '<error>"%s" cannot be a module: its %s would extend Gacela\'s %s.</error>',
            $path,
            $baseClass,
            $baseClass,
        ));
        $output->writeln('Choose another name, or add <comment>--short-name</comment>.');
    }

    /**
     * Why a `make:*` run wrote nothing, in one place so both makers refuse in
     * the same words.
     *
     * @param list<string> $paths
     */
    public static function refusedToOverwrite(OutputInterface $output, array $paths): void
    {
        $output->writeln(sprintf(
            '<error>%s already %s.</error>',
            implode(', ', $paths),
            count($paths) === 1 ? 'exists' : 'exist',
        ));
        $output->writeln(sprintf(
            'Nothing was written. Pass <comment>--force</comment> to replace %s.',
            count($paths) === 1 ? 'it' : 'them',
        ));
    }

    /**
     * @param list<string> $paths
     */
    public static function unscannedModulePaths(OutputInterface $output, array $paths, string $indent = ''): void
    {
        if ($paths !== []) {
            $output->writeln(sprintf(
                '%sNot scanned, not a directory: %s',
                $indent,
                implode(', ', $paths),
            ));
        }
    }

    /**
     * @param list<string> $scannedPaths
     * @param list<string> $unscannedPaths
     */
    private static function writeScannedPaths(
        OutputInterface $output,
        string $indent,
        array $scannedPaths,
        array $unscannedPaths = [],
    ): void {
        if ($scannedPaths !== []) {
            $output->writeln(sprintf('%sScanned: %s', $indent, implode(', ', $scannedPaths)));
        }

        self::unscannedModulePaths($output, $unscannedPaths, $indent);
    }
}
