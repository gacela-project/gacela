<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ModuleGraph;

use Gacela\StaticAnalysis\ModuleRules\ModuleRuleSet;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleViolation;
use Gacela\StaticAnalysis\NamespaceMatch;

use function array_keys;

/**
 * The declared module rules, checked against the project's graph. It reports
 * forbidden dependencies, and rules that name a module that no longer exists.
 */
final class ModuleRuleChecker
{
    /**
     * @param array<string, list<string>> $graph module namespace => the modules it depends on
     */
    public function check(array $graph, ModuleRuleSet $rules): ModuleRuleCheckResult
    {
        $violations = [];

        foreach ($graph as $module => $dependencies) {
            foreach ($dependencies as $dependency) {
                $violation = $rules->violationFor($module, $dependency);
                if ($violation instanceof ModuleRuleViolation) {
                    $violations[] = $violation;
                }
            }
        }

        return new ModuleRuleCheckResult($violations, $this->unknownNamespaces($rules, array_keys($graph)));
    }

    /**
     * @param list<string> $modules
     *
     * @return list<string>
     */
    private function unknownNamespaces(ModuleRuleSet $rules, array $modules): array
    {
        $unknown = [];

        foreach ($rules->declaredNamespaces() as $namespace) {
            if (!$this->coversAnyModule($namespace, $modules)) {
                $unknown[] = $namespace;
            }
        }

        return $unknown;
    }

    /**
     * A namespace that is no module itself is still valid when modules live below it:
     * that is how a rule covers a whole area of the app.
     *
     * @param list<string> $modules
     */
    private function coversAnyModule(string $namespace, array $modules): bool
    {
        foreach ($modules as $module) {
            if (NamespaceMatch::covers($namespace, $module)) {
                return true;
            }
        }

        return false;
    }
}
