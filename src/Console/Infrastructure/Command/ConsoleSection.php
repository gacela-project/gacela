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
     * Why a module-listing run found nothing, in one place so every command
     * that discovers modules answers in the same words.
     *
     * A filter that matched nothing and a project where nothing is a module are
     * different answers, and `No modules match filter ""` gave the second in
     * the words of the first -- quoting a filter the reader never typed.
     *
     * The empty case names the cause worth naming: discovery reflects on the
     * class to see whether it descends from `AbstractFacade`, so a Facade whose
     * namespace composer cannot map is skipped in silence. The files are right
     * there on disk, which is what makes an empty list read as a bug in the
     * command rather than in the autoload map.
     *
     * It used to say "the filename carries the suffix", which is not what
     * decides anything here: `AllAppModulesFinder` accepts by inheritance and
     * never looks at a suffix, so a class extending `AbstractFacade` is a
     * module whatever it is called. Sending a reader whose module is missing
     * to rename files costs them the one thing this sentence exists to save.
     * What the filename *does* decide is the class name discovery looks for,
     * so a file declaring a differently named class is skipped -- which is the
     * true half of what the old wording was reaching for.
     *
     * Both answers name the paths that were scanned. `appModulePaths` narrows
     * discovery to a subset of the project, so a module outside that subset is
     * absent for a reason no amount of looking at the module itself reveals.
     *
     * An entry that is not a directory is reported apart from the ones that
     * were walked, never among them: the two need opposite reactions, one
     * saying where to look for the missing module and the other that the
     * configuration names somewhere that is not there.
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
     * Said only when it is true: a mapping added by hand to composer.json has
     * no effect until Composer writes its autoloader again, and until then the
     * files are there but no command finds the module.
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
     * What a `--dry-run` would write.
     *
     * "would replace" is said separately from "would create" because they are
     * different answers: one of them loses whatever is in the file, and a
     * preview that called both "would write" would hide exactly the case
     * somebody runs a preview to check.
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
