<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\ModuleGraph\CycleAllowList;
use Gacela\Console\Domain\ModuleGraph\CycleCheckResult;
use Gacela\Console\Domain\ModuleGraph\MalformedCycleAllowListException;
use Gacela\Console\Domain\ModuleGraph\ModuleNeighbourhood;
use Gacela\Console\Domain\ModuleGraph\ModuleRuleCheckResult;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Gacela\StaticAnalysis\ModuleRules\MalformedModuleRulesException;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleSet;
use JsonException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;

use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * @method ConsoleFacade getFacade()
 */
#[ServiceMap(method: 'getFacade', className: ConsoleFacade::class)]
final class DebugGraphCommand extends Command
{
    use ServiceResolverAwareTrait;

    private const FORMATS = ['text', 'mermaid', 'graphviz', 'json'];

    protected function configure(): void
    {
        $this->setName('debug:graph')
            ->setDescription('Show the module dependency graph (which module imports which)')
            ->addArgument('filter', InputArgument::OPTIONAL, 'A module name (or a part of it): show what it uses and who uses it', null, fn (): array => ModuleCompletion::names($this->getFacade()->findAllAppModules()))
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text, mermaid, graphviz, or json', 'text')
            ->addOption('json', 'j', InputOption::VALUE_NONE, 'Shorthand for --format=json')
            ->addOption('compare-to', 'c', InputOption::VALUE_REQUIRED, 'Path to a JSON graph (from --format=json) to diff the current graph against')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Exit non-zero when the graph contains a dependency cycle')
            ->addOption('allowed-cycles', null, InputOption::VALUE_REQUIRED, 'Path to a JSON file of reviewed cycles, each with a "modules" list and a "reason"')
            ->addOption('rules', null, InputOption::VALUE_REQUIRED, 'Path to a JSON file of declared module rules, each with a "from", either "allow" or "deny", and a "reason"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = ConsoleInput::format($input);
        $unknownFormat = ConsoleChoice::unknown('format', $format, self::FORMATS);
        if ($unknownFormat !== null) {
            $output->writeln($unknownFormat);

            return self::FAILURE;
        }

        $filter = ConsoleInput::argument($input, 'filter');
        $modules = $this->getFacade()->findAllAppModules();

        $compareTo = ConsoleInput::option($input, 'compare-to');
        if ($compareTo !== '') {
            // A diff checks nothing, and its output is a report CI posts as it
            // is: a gate asked for beside it was skipped with a zero exit.
            $gates = $input->getOption('check') === true
                ? ['--check', ...$this->optionsNeedingCheck($input)]
                : $this->optionsNeedingCheck($input);
            if ($gates !== []) {
                $output->writeln(sprintf(
                    '<error>--compare-to only writes a diff, and would ignore %s.</error>',
                    implode(' and ', $gates),
                ));
                $output->writeln('Run <comment>debug:graph --check</comment> as a separate step.');

                return self::FAILURE;
            }

            // Same rule for the format: a CI job asking for a JSON diff would
            // get markdown and a zero exit.
            if ($format !== 'text') {
                $output->writeln(sprintf(
                    '<error>--compare-to only writes a markdown diff, and would ignore %s.</error>',
                    $input->getOption('json') === true ? '--json' : '--format=' . $format,
                ));

                return self::FAILURE;
            }

            return $this->writeDiff($compareTo, $modules, $filter, $output);
        }

        if ($input->getOption('check') === true) {
            return $this->check($modules, $filter, $format, $input, $output);
        }

        // Both files are only read by --check, and a CI job that passes one
        // without it gets a printed graph and a zero exit: a gate that looks
        // green while checking nothing. Refused rather than implied, because
        // --check also decides cycles, and turning it on for someone who asked
        // for neither is a different command than the one they wrote.
        $ignored = $this->optionsNeedingCheck($input);
        if ($ignored !== []) {
            $output->writeln(sprintf(
                '<error>%s only %s with --check, and this run would report nothing.</error>',
                implode(' and ', $ignored),
                count($ignored) === 1 ? 'applies' : 'apply',
            ));
            $output->writeln(sprintf('Add <comment>--check</comment>: <comment>debug:graph --check %s=...</comment>', $ignored[0]));

            return self::FAILURE;
        }

        $graph = $this->getFacade()->buildModuleGraph($filter, $modules);
        if ($graph === [] && $format === 'text') {
            $this->writeNoModulesFound($filter, $modules, $output);

            return self::SUCCESS;
        }

        $output->write($this->getFacade()->formatModuleGraph($graph, $format));

        return self::SUCCESS;
    }

    /**
     * Writes the markdown diff, or nothing at all when the graph is unchanged.
     *
     * Emitting nothing is the contract CI relies on: an empty report means
     * "no comment to post". A missing or unparseable baseline is a setup error,
     * not a graph change, so it fails loudly instead of reporting no changes.
     *
     * @param list<AppModule> $modules
     */
    private function writeDiff(string $baselinePath, array $modules, string $filter, OutputInterface $output): int
    {
        $graph = $this->getFacade()->buildModuleGraph($filter, $modules);
        $base = $this->readBaseline($baselinePath, $output);
        if ($base === null) {
            return self::FAILURE;
        }

        $diff = $this->getFacade()->diffModuleGraph($base, $graph);
        if ($filter !== '') {
            $diff = ModuleNeighbourhood::of($filter, $modules)->diff($diff, $filter);
        }

        if (!$diff->hasChanges()) {
            return self::SUCCESS;
        }

        $output->write($this->getFacade()->formatModuleGraphDiff($diff, $graph));

        return self::SUCCESS;
    }

    /**
     * The gate: cycles nobody declared, allowances that outlived their cycle,
     * and dependencies a declared rule forbids.
     *
     * Both halves are self-invalidating, which is the point. A reviewed cycle
     * recorded only in prose is a decision the tooling cannot see, and an
     * allow-list that outlives what it allows is worse, because it looks like
     * the check is still watching. A module rule about a module nobody has any
     * more reads exactly the same way.
     *
     * Cycles are looked for in the graph of every module: one that a filtered
     * module is in goes through modules that the filter leaves out.
     *
     * @param list<AppModule> $modules
     */
    private function check(array $modules, string $filter, string $format, InputInterface $input, OutputInterface $output): int
    {
        $asked = ModuleNeighbourhood::of($filter, $modules);
        if ($filter !== '' && $asked->isEmpty()) {
            if ($format === 'json') {
                $output->writeln(ConsoleJson::encode(['error' => sprintf('No modules match filter "%s"', $filter)]));
            } else {
                $this->writeNoModulesFound($filter, $modules, $output);
            }

            return self::FAILURE;
        }

        $allowList = $this->readAllowList(ConsoleInput::option($input, 'allowed-cycles'), $output);
        if (!$allowList instanceof CycleAllowList) {
            return self::FAILURE;
        }

        $rules = $this->readRuleSet(ConsoleInput::option($input, 'rules'), $output);
        if (!$rules instanceof ModuleRuleSet) {
            return self::FAILURE;
        }

        $graph = $this->getFacade()->buildModuleGraph('', $modules);
        $cycles = $this->getFacade()->detectModuleCycles($graph);
        $cycleResult = $allowList->check($cycles);
        $ruleResult = $this->getFacade()->checkModuleRules($graph, $rules);
        if ($filter !== '') {
            $cycles = $asked->cycles($cycles);
            $cycleResult = new CycleCheckResult(
                $asked->cycles($cycleResult->undeclaredCycles),
                $asked->cycles($cycleResult->staleAllowances),
            );
            // A rule for a namespace without a module says nothing about this one.
            $ruleResult = new ModuleRuleCheckResult($asked->violations($ruleResult->violations), []);
        }

        if ($format === 'json') {
            $output->writeln($this->checkReportAsJson($cycleResult, $ruleResult));
        } else {
            $this->writeCycleReport($cycles, $allowList, $cycleResult, $output);
            $this->writeRuleReport($ruleResult, $rules, $output);
        }

        return $cycleResult->isClean() && $ruleResult->isClean() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param list<AppModule> $modules
     */
    private function writeNoModulesFound(string $filter, array $modules, OutputInterface $output): void
    {
        ConsoleSection::noModulesFound(
            $output,
            $filter,
            '',
            $this->getFacade()->scannedModulePaths(),
            $this->getFacade()->unscannedModulePaths(),
            $filter === '' ? '' : ModuleSuggestions::for($filter, $modules),
            $filter === '' ? $this->getFacade()->findUndiscoveredFacadeFiles() : [],
        );
    }

    /**
     * The options `check()` alone reads, when it is not going to run.
     *
     * @return list<string>
     */
    private function optionsNeedingCheck(InputInterface $input): array
    {
        $ignored = [];

        foreach (['--rules' => 'rules', '--allowed-cycles' => 'allowed-cycles'] as $flag => $option) {
            if (ConsoleInput::option($input, $option) !== '') {
                $ignored[] = $flag;
            }
        }

        return $ignored;
    }

    /**
     * @return array<string, list<string>>|null null after reporting why the file is unusable
     */
    private function readBaseline(string $path, OutputInterface $output): ?array
    {
        $decoded = $this->readJsonFile($path, 'graph to compare to', $output);
        if ($decoded === null) {
            return null;
        }

        $graph = [];

        /** @var mixed $dependencies */
        foreach ($decoded as $module => $dependencies) {
            $names = $this->namesIn($dependencies);

            if (!is_string($module) || $names === null) {
                $output->writeln(sprintf('<error>"%s" is not a module graph. Write one with debug:graph --json.</error>', $path));

                return null;
            }

            $graph[$module] = $names;
        }

        return $graph;
    }

    /**
     * @return list<string>|null null for anything but a collection of strings
     */
    private function namesIn(mixed $dependencies): ?array
    {
        if (!is_array($dependencies)) {
            return null;
        }

        $names = [];

        /** @var mixed $name */
        foreach ($dependencies as $name) {
            if (!is_string($name)) {
                return null;
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * Null after reporting why the allow list is unusable; an empty list when
     * none was asked for.
     */
    private function readAllowList(string $path, OutputInterface $output): ?CycleAllowList
    {
        if ($path === '') {
            return CycleAllowList::empty();
        }

        $decoded = $this->readJsonFile($path, 'allowed cycles', $output);
        if ($decoded === null) {
            return null;
        }

        try {
            return CycleAllowList::fromDecodedJson($decoded);
        } catch (MalformedCycleAllowListException $malformedCycleAllowListException) {
            $output->writeln(sprintf('<error>%s</error>', $malformedCycleAllowListException->getMessage()));

            return null;
        }
    }

    /**
     * Null after reporting why the rules file is unusable; an empty set when
     * none was asked for.
     */
    private function readRuleSet(string $path, OutputInterface $output): ?ModuleRuleSet
    {
        if ($path === '') {
            return ModuleRuleSet::empty();
        }

        try {
            return ModuleRuleSet::fromFile($path);
        } catch (MalformedModuleRulesException $malformedModuleRulesException) {
            $output->writeln(sprintf('<error>%s</error>', $malformedModuleRulesException->getMessage()));

            return null;
        }
    }

    /**
     * @param list<list<string>> $cycles
     */
    private function writeCycleReport(array $cycles, CycleAllowList $allowList, CycleCheckResult $result, OutputInterface $output): void
    {
        foreach ($cycles as $cycle) {
            $reason = $allowList->reasonFor($cycle);
            if ($reason !== null) {
                $output->writeln(sprintf('<comment>~ allowed cycle:</comment> %s <fg=gray>(%s)</>', implode(' -> ', $cycle), $reason));
            }
        }

        foreach ($result->undeclaredCycles as $cycle) {
            $output->writeln(sprintf('<error>✗ Dependency cycle:</error> %s', implode(' -> ', $cycle)));
        }

        foreach ($result->staleAllowances as $cycle) {
            $output->writeln(sprintf(
                '<error>✗ Allowed cycle no longer exists:</error> %s. Remove it from the allow list.',
                implode(' -> ', $cycle),
            ));
        }

        if ($result->isClean()) {
            $output->writeln('<fg=green>✓ No undeclared module dependency cycles</>');
        }
    }

    /**
     * Silent when no rules were declared: a green line about a check that never
     * ran is the thing this whole file is written against.
     */
    private function writeRuleReport(ModuleRuleCheckResult $result, ModuleRuleSet $rules, OutputInterface $output): void
    {
        foreach ($result->violations as $violation) {
            $output->writeln(sprintf(
                '<error>✗ Forbidden dependency:</error> %s -> %s <fg=gray>(%s)</>',
                $violation->from,
                $violation->to,
                $violation->reason,
            ));
        }

        foreach ($result->unknownNamespaces as $namespace) {
            $output->writeln(sprintf(
                '<error>✗ Module rule governs nothing:</error> %s matches no module. Remove the rule, or fix the namespace.',
                $namespace,
            ));
        }

        if ($rules->isEmpty()) {
            return;
        }

        if ($result->isClean()) {
            $output->writeln('<fg=green>✓ No forbidden module dependencies</>');
        }
    }

    /**
     * The same findings as a machine-readable report, for a CI job that wants to
     * do more than test an exit code.
     */
    private function checkReportAsJson(CycleCheckResult $cycleResult, ModuleRuleCheckResult $ruleResult): string
    {
        $forbidden = [];
        foreach ($ruleResult->violations as $violation) {
            $forbidden[] = [
                'from' => $violation->from,
                'to' => $violation->to,
                'reason' => $violation->reason,
            ];
        }

        return ConsoleJson::encode([
            'undeclaredCycles' => $cycleResult->undeclaredCycles,
            'staleAllowedCycles' => $cycleResult->staleAllowances,
            'forbiddenDependencies' => $forbidden,
            'unknownRuleNamespaces' => $ruleResult->unknownNamespaces,
        ]);
    }

    /**
     * @return array<array-key, mixed>|null null after reporting why the file is unusable
     */
    private function readJsonFile(string $path, string $label, OutputInterface $output): ?array
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            $output->writeln(sprintf('<error>Cannot read the %s: "%s"</error>', $label, $path));

            return null;
        }

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            $output->writeln(sprintf('<error>"%s" is not valid JSON: %s</error>', $path, $jsonException->getMessage()));

            return null;
        }

        if (!is_array($decoded)) {
            $output->writeln(sprintf('<error>"%s" must contain a JSON array or object.</error>', $path));

            return null;
        }

        return $decoded;
    }
}
