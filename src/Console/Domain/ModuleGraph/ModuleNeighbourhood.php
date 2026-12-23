<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ModuleGraph;

use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleViolation;

use function array_filter;
use function array_values;
use function str_contains;
use function str_replace;

/**
 * The part of a graph that a filter asks about: the modules it matches, what
 * they depend on, and who depends on them. Cut from the graph of every module,
 * because an edge needs both of its ends to be known.
 */
final class ModuleNeighbourhood
{
    /**
     * @param array<string, true> $names
     */
    private function __construct(
        private readonly array $names,
    ) {
    }

    /**
     * @param list<AppModule> $modules every module of the project
     */
    public static function of(string $filter, array $modules): self
    {
        $names = [];
        foreach ($modules as $module) {
            if ($module->matches($filter)) {
                $names[$module->fullModuleName()] = true;
            }
        }

        return new self($names);
    }

    public function isEmpty(): bool
    {
        return $this->names === [];
    }

    /**
     * A module that is only here because it uses a matched one keeps those
     * edges alone.
     *
     * @param array<string, list<string>> $graph
     *
     * @return array<string, list<string>>
     */
    public function graph(array $graph): array
    {
        $near = [];
        foreach ($graph as $module => $dependencies) {
            $isMatch = isset($this->names[$module]);
            $kept = $isMatch ? $dependencies : array_values(array_filter($dependencies, $this->has(...)));

            if ($isMatch || $kept !== []) {
                $near[$module] = $kept;
            }
        }

        return $near;
    }

    /**
     * @param list<list<string>> $cycles
     *
     * @return list<list<string>>
     */
    public function cycles(array $cycles): array
    {
        return array_values(array_filter(
            $cycles,
            fn (array $cycle): bool => array_filter($cycle, $this->has(...)) !== [],
        ));
    }

    /**
     * @param list<ModuleRuleViolation> $violations
     *
     * @return list<ModuleRuleViolation>
     */
    public function violations(array $violations): array
    {
        return array_values(array_filter(
            $violations,
            fn (ModuleRuleViolation $violation): bool => $this->has($violation->from) || $this->has($violation->to),
        ));
    }

    /**
     * A module comes and goes in such a graph with its edges to the matched
     * ones, which does not make it new or removed. A removed one has no Facade
     * any more to ask, only its name.
     */
    public function diff(GraphDiffResult $diff, string $filter): GraphDiffResult
    {
        $part = str_replace('/', '\\', $filter);

        return new GraphDiffResult(
            array_values(array_filter($diff->addedModules, $this->has(...))),
            array_values(array_filter($diff->removedModules, static fn (string $module): bool => str_contains($module . '\\', $part))),
            $diff->addedEdges,
            $diff->removedEdges,
        );
    }

    private function has(string $module): bool
    {
        return isset($this->names[$module]);
    }
}
