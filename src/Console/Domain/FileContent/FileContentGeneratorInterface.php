<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\FileContent;

use Gacela\Console\Domain\CommandArguments\CommandArguments;

/**
 * @psalm-type ScaffoldFile = array{string, string}
 * @psalm-type PlannedFile = array{path: string, exists: bool}
 */
interface FileContentGeneratorInterface
{
    /**
     * @param string $subDirectory optional sub-directory (relative to the module dir) to place the file in
     *
     * @return string path result where the file was generated
     */
    public function generate(CommandArguments $commandArguments, string $filename, bool $withShortName = false, string $subDirectory = ''): string;

    /**
     * Where `generate()` would write, without writing it.
     */
    public function targetPath(CommandArguments $commandArguments, string $filename, bool $withShortName, string $subDirectory): string;

    /**
     * Which of the given targets already exist on disk. Asked before anything is
     * written, so that no module is left half replaced.
     *
     * @param list<ScaffoldFile> $files [filename, subDirectory] pairs
     *
     * @return list<string> the paths that exist, in the order given
     */
    public function existingTargets(CommandArguments $commandArguments, array $files, bool $withShortName): array;

    /**
     * Every target a run would write, and whether each one is already there, for
     * `--dry-run`. The paths are resolved as in generation.
     *
     * @param list<ScaffoldFile> $files [filename, subDirectory] pairs
     *
     * @return list<PlannedFile> in the order given
     */
    public function plannedTargets(CommandArguments $commandArguments, array $files, bool $withShortName): array;

    /**
     * Why each filename without a template has none. Asked before anything is written,
     * so no files are left behind by a run that fails.
     *
     * @param list<string> $filenames
     *
     * @return list<string> one message per filename without a template
     */
    public function missingTemplates(array $filenames): array;
}
