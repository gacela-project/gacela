<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\ClassAnalyserInterface;
use Gacela\StaticAnalysis\ModuleBoundary;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleSet;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleViolation;
use Gacela\StaticAnalysis\ReferencedClasses;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Stmt\ClassLike;

use function sprintf;

/**
 * The dependencies a project declared it would not have, reported on the line that
 * creates them. `debug:graph --check` applies the same rules file to the whole graph.
 *
 * `#[PublicApi]` is not honoured here, unlike in the two cross-module rules: it says a
 * class may be used without the Facade, not that the two modules may depend on each
 * other. `debug:graph --check` cannot see the attribute either.
 */
final class DeclaredModuleDependencyAnalyser implements ClassAnalyserInterface
{
    private readonly ModuleBoundary $boundary;

    /**
     * @param list<string> $sharedNamespaces namespaces exempt from the rules
     *                                       (shared kernels): references into
     *                                       them are always allowed, and classes
     *                                       inside them are not checked
     */
    public function __construct(
        string $rootNamespace,
        private readonly ModuleRuleSet $rules,
        int $modulePathSegments = 1,
        array $sharedNamespaces = [],
    ) {
        // No public-api segments: see the class docblock. What a module exports
        // is not what a rules file allows another module to depend on.
        $this->boundary = new ModuleBoundary($rootNamespace, $modulePathSegments, $sharedNamespaces, []);
    }

    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array
    {
        if ($this->rules->isEmpty()) {
            return [];
        }

        $currentClass = $class->name();
        $currentModule = $this->boundary->judgedModuleOf($currentClass);
        if ($currentModule === null) {
            return [];
        }

        $violations = [];
        $seen = [];

        foreach (ReferencedClasses::in($node) as $referenced) {
            $referencedModule = $this->boundary->crossedBy($currentModule, $referenced);
            if ($referencedModule === null) {
                continue;
            }

            // One forbidden module reached from twenty places is one boundary to
            // fix, and the rule that forbids it is the same rule every time.
            if (isset($seen[$referencedModule])) {
                continue;
            }

            $violation = $this->rules->violationFor($currentModule, $referencedModule);
            if (!$violation instanceof ModuleRuleViolation) {
                continue;
            }

            $seen[$referencedModule] = true;
            $violations[] = new Violation(
                sprintf(
                    '%s must not depend on %s: %s',
                    $currentModule,
                    $referencedModule,
                    $violation->reason,
                ),
                'gacela.declaredModuleDependency',
                sprintf('Drop the dependency on %s, or change the rule that forbids it.', $referencedModule),
            );
        }

        return $violations;
    }
}
