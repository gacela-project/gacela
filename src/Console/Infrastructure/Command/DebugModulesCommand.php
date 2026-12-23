<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\Application\Debug\ConstructorInspection;
use Gacela\Console\Application\Debug\ConstructorInspector;
use Gacela\Console\Application\Debug\ParameterInspection;
use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Framework\ClassResolver\ClassNameFinder\ClassValidator;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

use function array_map;
use function count;
use function json_encode;
use function sprintf;
use function strlen;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * @method ConsoleFacade getFacade()
 */
#[ServiceMap(method: 'getFacade', className: ConsoleFacade::class)]
final class DebugModulesCommand extends Command
{
    use ServiceResolverAwareTrait;

    protected function configure(): void
    {
        $this->setName('debug:modules')
            ->setDescription('Show dependency resolvability of every Gacela module pillar (Facade, Factory, Config, Provider)')
            ->setHelp($this->getHelpText())
            ->addArgument('filter', InputArgument::OPTIONAL, 'Restrict output to a namespace substring (e.g. "App\\\\Shop") or a directory on disk (e.g. "src/")', '', fn (): array => ModuleCompletion::names($this->getFacade()->findAllAppModules()))
            ->addOption('detail', 'd', InputOption::VALUE_NONE, 'Include every parameter, not just unresolvable ones')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Exit non-zero when a pillar has a parameter the container cannot satisfy, for CI')
            ->addOption('json', 'j', InputOption::VALUE_NONE, 'Report as a JSON document instead of text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $filter */
        $filter = $input->getArgument('filter');
        $detail = $input->getOption('detail') === true;
        $check = $input->getOption('check') === true;
        $asJson = ConsoleInput::format($input) === 'json';

        $pathFilter = $this->asPathFilter($filter);
        $namespaceFilter = $pathFilter === null ? $filter : '';

        try {
            $modules = $this->getFacade()->findAllAppModules($namespaceFilter);
        } catch (Throwable $throwable) {
            // A document either way: a consumer that pipes this into a parser
            // gets one on the run that failed too, rather than a line of prose
            // where it expected JSON.
            $output->writeln($asJson
                ? $this->encode(['status' => 'error', 'error' => $throwable->getMessage()])
                : sprintf('<error>Could not discover modules: %s</error>', $throwable->getMessage()));

            return Command::FAILURE;
        }

        if ($pathFilter !== null) {
            $modules = $this->filterModulesByPath($modules, $pathFilter);
        }

        $inspected = $this->inspect($modules);

        if ($asJson) {
            $output->writeln($this->encode($this->asDocument($inspected, $detail)));

            return $check ? $this->checkExitCode($inspected['faults']) : Command::SUCCESS;
        }

        $this->writeHeader($output, $filter);

        if ($modules === []) {
            ConsoleSection::noModulesFound(
                $output,
                $filter,
                '  ',
                $this->getFacade()->scannedModulePaths(),
                $this->getFacade()->unscannedModulePaths(),
                $namespaceFilter === '' ? '' : ModuleSuggestions::for($namespaceFilter, $this->getFacade()->findAllAppModules()),
                $filter === '' ? $this->getFacade()->findUndiscoveredFacadeFiles() : [],
            );
            $output->writeln('');
            return Command::SUCCESS;
        }

        $this->writeModules($output, $inspected['modules'], $detail);
        $this->writeSummary($output, $inspected['moduleCount'], $inspected['pillarCount'], $inspected['unresolvable']);

        if (!$check) {
            return Command::SUCCESS;
        }

        $this->writeCheckProse($output, $inspected['faults'], $inspected['notInspected']);

        return $this->checkExitCode($inspected['faults']);
    }

    /**
     * Every pillar of every module, inspected once.
     *
     * The counting used to happen while the text was being written, which is
     * why there was no second way to render it. Nothing here writes.
     *
     * @param list<AppModule> $modules
     *
     * @return array{modules: list<array{name: string, pillars: list<ConstructorInspection>}>, moduleCount: int, pillarCount: int, unresolvable: int, faults: int, notInspected: int}
     */
    private function inspect(array $modules): array
    {
        $inspector = new ConstructorInspector();
        $rows = [];
        $pillarCount = 0;
        $unresolvable = 0;
        $faults = 0;
        $notInspected = 0;

        foreach ($modules as $module) {
            $pillars = [];

            foreach ($this->existingPillarClasses($module) as $pillarClass) {
                ++$pillarCount;
                $inspection = $inspector->inspect($pillarClass);
                $unresolvable += $inspection->unresolvableCount();
                $faults += $inspection->faultCount();
                $notInspected += $inspection->notInspectedCount();

                $pillars[] = $inspection;
            }

            $rows[] = ['name' => $module->fullModuleName(), 'pillars' => $pillars];
        }

        return [
            'modules' => $rows,
            'moduleCount' => count($rows),
            'pillarCount' => $pillarCount,
            'unresolvable' => $unresolvable,
            'faults' => $faults,
            'notInspected' => $notInspected,
        ];
    }

    /**
     * The same report as a document, for the CI job `--check` already serves.
     *
     * `--check` answers "did anything fail" with an exit code; a job that wants
     * to say *which* pillar, and repeat the parameter into a review comment,
     * had to parse the prose. `doctor --json` and `debug:graph --check
     * --format=json` exist for the same reason.
     *
     * `--detail` means here what it means in the text report: without it only
     * the unresolvable parameters are listed. `status` carries the verdict on
     * every run, but the exit code still only changes under `--check`, so
     * adding `--json` to an existing command cannot alter what a build does.
     *
     * @param array{modules: list<array{name: string, pillars: list<ConstructorInspection>}>, moduleCount: int, pillarCount: int, unresolvable: int, faults: int, notInspected: int} $inspected
     *
     * @return array<string, mixed>
     */
    private function asDocument(array $inspected, bool $detail): array
    {
        $modules = [];

        foreach ($inspected['modules'] as $module) {
            $pillars = [];

            foreach ($module['pillars'] as $inspection) {
                $parameters = $detail ? $inspection->parameters : $inspection->unresolvableParameters();

                $pillars[] = [
                    'class' => $inspection->className,
                    'hasConstructor' => $inspection->hasConstructor,
                    'resolvable' => $inspection->resolvableCount(),
                    'unresolvable' => $inspection->unresolvableCount(),
                    'parameters' => array_map(
                        static fn (ParameterInspection $parameter): array => [
                            // The inspector stores the name with its `$`, which
                            // is how both text reports print it. A document is
                            // matched against reflection rather than read, so
                            // it carries the name itself. `ltrim` stays right
                            // if that sigil ever moves to the render site.
                            'name' => ltrim($parameter->name, '$'),
                            'type' => $parameter->renderedType,
                            'status' => $parameter->status->value,
                            'detail' => $parameter->detail,
                            'resolvable' => $parameter->isResolvable(),
                        ],
                        $parameters,
                    ),
                ];
            }

            $modules[] = ['name' => $module['name'], 'pillars' => $pillars];
        }

        return [
            'status' => $inspected['faults'] === 0 ? 'ok' : 'error',
            'summary' => [
                'modules' => $inspected['moduleCount'],
                'pillars' => $inspected['pillarCount'],
                'unresolvable' => $inspected['unresolvable'],
                'faults' => $inspected['faults'],
                'notInspected' => $inspected['notInspected'],
            ],
            'modules' => $modules,
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function encode(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<array{name: string, pillars: list<ConstructorInspection>}> $modules
     */
    private function writeModules(OutputInterface $output, array $modules, bool $detail): void
    {
        foreach ($modules as $module) {
            $output->writeln(sprintf('  <fg=green>%s</>', $module['name']));

            foreach ($module['pillars'] as $inspection) {
                $this->writePillar($output, $inspection, $detail);
            }

            $output->writeln('');
        }
    }

    /**
     * The CI half. This command already counted the pillars nothing can build
     * and exited `SUCCESS` regardless, so acting on the count meant grepping
     * the output -- which is what an exit code exists to avoid.
     *
     * Only faults fail. A union-typed parameter is reported as unresolvable
     * because the inspector does not walk one, and failing a build over that
     * would blame a project for a gap in this tool rather than for anything it
     * did. It is still named, so a passing `--check` does not read as "every
     * parameter was checked".
     */
    private function writeCheckProse(OutputInterface $output, int $faultTotal, int $notInspectedTotal): void
    {
        if ($notInspectedTotal > 0) {
            $output->writeln(sprintf(
                '<comment>%d parameter%s not inspected (union or intersection types), and not counted against this check.</comment>',
                $notInspectedTotal,
                $notInspectedTotal === 1 ? '' : 's',
            ));
        }

        if ($faultTotal === 0) {
            $output->writeln('<fg=green>✓ Every inspected parameter can be satisfied.</>');

            return;
        }

        $output->writeln(sprintf(
            '<error>✗ %d parameter%s the container cannot satisfy.</error>',
            $faultTotal,
            $faultTotal === 1 ? '' : 's',
        ));
    }

    /**
     * Separated from the prose above so `--json --check` returns the same code
     * without writing a line into the document.
     */
    private function checkExitCode(int $faultTotal): int
    {
        return $faultTotal === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function asPathFilter(string $filter): ?string
    {
        // An empty filter is not a directory either, so it needs no case of its own.
        if (!is_dir($filter)) {
            return null;
        }

        $real = realpath($filter);
        return $real === false ? null : $real;
    }

    /**
     * @param list<AppModule> $modules
     *
     * @return list<AppModule>
     */
    private function filterModulesByPath(array $modules, string $path): array
    {
        // $path comes from realpath(), which never leaves a trailing separator.
        $prefix = $path . DIRECTORY_SEPARATOR;
        $matching = [];

        foreach ($modules as $module) {
            $file = $this->facadeFilename($module->facadeClass());
            if ($file !== null && str_starts_with($file, $prefix)) {
                $matching[] = $module;
            }
        }

        return $matching;
    }

    /**
     * @param class-string $className
     */
    private function facadeFilename(string $className): ?string
    {
        try {
            $file = (new ReflectionClass($className))->getFileName();
        } catch (ReflectionException) {
            return null;
        }

        return $file === false ? null : $file;
    }

    /**
     * Combine what discovery reported with conventional-name probes so that a
     * pillar class present on disk is still inspected even when its resolver
     * would fail to instantiate it (e.g. a factory whose ctor takes an unbound
     * dependency — exactly the failure mode we want to surface).
     *
     * @return list<class-string>
     */
    private function existingPillarClasses(AppModule $module): array
    {
        $pillars = [$module->facadeClass()];

        foreach ($this->pillarsBySuffix($module) as $pillar) {
            if ($pillar === null) {
                continue;
            }

            $pillars[] = $pillar;
        }

        return $pillars;
    }

    /**
     * @return array<string, ?class-string>
     */
    private function pillarsBySuffix(AppModule $module): array
    {
        $facade = $module->facadeClass();

        return [
            'Factory' => $module->factoryClass() ?? $this->classByConvention($facade, 'Factory'),
            'Config' => $module->configClass() ?? $this->classByConvention($facade, 'Config'),
            'Provider' => $module->providerClass() ?? $this->classByConvention($facade, 'Provider'),
        ];
    }

    /**
     * @param class-string $facadeClass
     *
     * @return ?class-string
     */
    private function classByConvention(string $facadeClass, string $suffix): ?string
    {
        if (!str_ends_with($facadeClass, 'Facade')) {
            return null;
        }

        $candidate = substr($facadeClass, 0, -strlen('Facade')) . $suffix;

        // The resolver asked for it already, and its file may hold another class.
        return (new ClassValidator())->isClassNameValid('\\' . $candidate) && class_exists($candidate, false) ? $candidate : null;
    }

    private function writeHeader(OutputInterface $output, string $filter): void
    {
        $title = $filter === ''
            ? 'Gacela modules: constructor resolvability'
            : sprintf('Gacela modules matching "%s"', $filter);

        ConsoleSection::title($output, $title);
    }

    private function writePillar(OutputInterface $output, ConstructorInspection $inspection, bool $detail): void
    {
        if (!$inspection->hasConstructor) {
            $output->writeln(sprintf('    <fg=green>✓</> %s <fg=cyan>(no constructor)</>', $inspection->className));
            return;
        }

        if ($inspection->parameters === []) {
            $output->writeln(sprintf('    <fg=green>✓</> %s <fg=cyan>(constructor takes no parameters)</>', $inspection->className));
            return;
        }

        $marker = $inspection->isFullyResolvable() ? '<fg=green>✓</>' : '<fg=red>✗</>';

        $output->writeln(sprintf(
            '    %s %s <fg=cyan>(%d resolvable, %d unresolvable)</>',
            $marker,
            $inspection->className,
            $inspection->resolvableCount(),
            $inspection->unresolvableCount(),
        ));

        $parametersToList = $detail
            ? $inspection->parameters
            : $inspection->unresolvableParameters();

        foreach ($parametersToList as $parameter) {
            $output->writeln('       ' . $this->formatParameter($parameter));
        }
    }

    private function formatParameter(ParameterInspection $parameter): string
    {
        $marker = $parameter->isResolvable() ? '<fg=green>✓</>' : '<fg=red>✗</>';
        $detail = $parameter->isResolvable()
            ? $parameter->detail
            : sprintf('<fg=red>%s</>', $parameter->detail);

        return sprintf('%s %s %s (%s)', $marker, $parameter->name, $parameter->renderedType, $detail);
    }

    private function writeSummary(
        OutputInterface $output,
        int $moduleCount,
        int $pillarCount,
        int $unresolvableTotal,
    ): void {
        $output->writeln(sprintf(
            '<fg=cyan>Summary:</> %d %s, %d %s inspected, %d unresolvable %s',
            $moduleCount,
            $moduleCount === 1 ? 'module' : 'modules',
            $pillarCount,
            $pillarCount === 1 ? 'pillar' : 'pillars',
            $unresolvableTotal,
            $unresolvableTotal === 1 ? 'parameter' : 'parameters',
        ));

        if ($unresolvableTotal > 0) {
            $output->writeln('<comment>Run vendor/bin/gacela debug:dependencies \<class> for a per-class view.</comment>');
        }

        $output->writeln('');
    }

    private function getHelpText(): string
    {
        return <<<'HELP'
Walks every discovered Gacela module and inspects the constructor of each
pillar (Facade, Factory, Config, Provider) through the container, flagging
any parameter that cannot be resolved.

<info>Examples:</info>
  # Inspect every module
  vendor/bin/gacela debug:modules

  # Limit to modules whose name contains "Checkout"
  vendor/bin/gacela debug:modules Checkout

  # Show every parameter, not just the unresolvable ones
  vendor/bin/gacela debug:modules --detail

<comment>Complements:</comment>
  vendor/bin/gacela list:modules          list modules and their pillars
  vendor/bin/gacela debug:dependencies    deep-dive into one class
HELP;
    }
}
