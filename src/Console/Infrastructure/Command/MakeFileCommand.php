<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\CommandArguments\ModulePath;
use Gacela\Console\Domain\FilenameSanitizer\FilenameSanitizer;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

use Symfony\Component\Console\Output\OutputInterface;

use function array_map;
use function sprintf;

/**
 * @method ConsoleFacade getFacade()
 */
#[ServiceMap(method: 'getFacade', className: ConsoleFacade::class)]
final class MakeFileCommand extends Command
{
    use ServiceResolverAwareTrait;

    protected function configure(): void
    {
        // Not through the facade: `configure()` runs from the constructor, while
        // the provider that constructs this command is itself being resolved.
        $filenames = FilenameSanitizer::expectedFilenamesAsText(ResolvableTypes::declaredKinds());

        $this->setName('make:file')
            ->setDescription('Generate a ' . $filenames)
            ->addArgument('path', InputArgument::REQUIRED, 'The file path. For example "App/TestModule/TestSubModule"')
            ->addArgument('filenames', InputArgument::REQUIRED | InputArgument::IS_ARRAY, $filenames, null, static fn (): array => (new FilenameSanitizer(ResolvableTypes::declaredKinds()))->getExpectedFilenames())
            ->addOption('short-name', 's', InputOption::VALUE_NONE, 'Remove module prefix to the class name')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Replace files that already exist')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report the files that would be written, and write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $inputFileNames */
        $inputFileNames = $input->getArgument('filenames');

        // A word naming no kind is wrong input, so it is shown as an error and not
        // as an uncaught exception.
        try {
            $filenames = array_map(
                fn (string $raw): string => $this->getFacade()->sanitizeFilename($raw),
                $inputFileNames,
            );
        } catch (RuntimeException $runtimeException) {
            $output->writeln(sprintf('<error>%s</error>', $runtimeException->getMessage()));

            return self::FAILURE;
        }

        $path = ConsoleInput::argument($input, 'path');

        // A segment that is not a PHP label would generate files that cannot be
        // parsed.
        $unusable = ModulePath::firstUnusableSegment($path);
        if ($unusable !== null) {
            ConsoleSection::unusablePathSegment($output, $path, $unusable);

            return self::FAILURE;
        }

        $shortName = $input->getOption('short-name') === true;
        $clash = ModulePath::clashWithABaseClass($path, $shortName, $filenames);
        if ($clash !== null) {
            ConsoleSection::clashWithABaseClass($output, $path, $clash);

            return self::FAILURE;
        }

        $commandArguments = $this->getFacade()->parseArguments($path);

        $files = array_map(static fn (string $filename): array => [$filename, ''], $filenames);

        // Every template is found before any file is written, and before a
        // dry run promises files the real run could not write.
        $missing = $this->getFacade()->missingTemplates($filenames);
        if ($missing !== []) {
            foreach ($missing as $message) {
                $output->writeln(sprintf('<error>%s</error>', $message));
            }

            return self::FAILURE;
        }

        // Check every target before writing any of them, so a run that would
        // replace hand-written code refuses instead.
        if ($input->getOption('force') !== true) {
            $existing = $this->getFacade()->existingGeneratedFiles($commandArguments, $files, $shortName);

            if ($existing !== []) {
                ConsoleSection::refusedToOverwrite($output, $existing);

                return self::FAILURE;
            }
        }

        // After the refusal above, so the preview matches what a run would do.
        if ($input->getOption('dry-run') === true) {
            ConsoleSection::plannedFiles(
                $output,
                $this->getFacade()->plannedGeneratedFiles($commandArguments, $files, $shortName),
            );

            return self::SUCCESS;
        }

        $absolutePath = '';
        foreach ($filenames as $filename) {
            $absolutePath = $this->getFacade()->generateFileContent(
                $commandArguments,
                $filename,
                $shortName,
            );
            $output->writeln(sprintf("> Path '%s' created successfully", $absolutePath));
        }

        ConsoleSection::autoloadHint($output, $commandArguments->namespace(), $absolutePath);

        return self::SUCCESS;
    }
}
