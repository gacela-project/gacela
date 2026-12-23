<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Rules;

use Gacela\StaticAnalysis\PublicApiSurface;
use Gacela\StaticAnalysis\Rules\CrossModuleMethodCallAnalyser;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Rule;
use PHPStan\Type\TypeCombinator;

use function array_diff;
use function array_values;

/**
 * @implements Rule<Expr>
 *
 * @see CrossModuleMethodCallAnalyser for what is checked and why
 */
final class CrossModuleMethodCallRule implements Rule
{
    private readonly CrossModuleMethodCallAnalyser $analyser;

    /**
     * @param list<string> $sharedNamespaces  namespaces exempt from the boundary
     *                                        check (shared kernels)
     * @param list<string> $ignoreReceivers   classes and interfaces a call may land
     *                                        on whatever module they belong to
     * @param list<string> $publicApiSegments sub-namespace names a module publishes;
     *                                        an empty list turns the convention off,
     *                                        leaving `#[PublicApi]` as the only way
     *                                        to export a class
     */
    public function __construct(
        string $rootNamespace,
        int $modulePathSegments = 1,
        array $sharedNamespaces = [],
        array $ignoreReceivers = [],
        array $publicApiSegments = PublicApiSurface::DEFAULT_SEGMENTS,
    ) {
        $this->analyser = new CrossModuleMethodCallAnalyser(
            $rootNamespace,
            $modulePathSegments,
            $sharedNamespaces,
            $ignoreReceivers,
            $publicApiSegments,
        );
    }

    /**
     * A method call rather than the class node, because only the scope at the
     * call site knows what the receiver is. The class-level scope the sibling
     * rule runs in resolves every local expression to `mixed`.
     *
     * Any expression, because `$this->ledger->total(...)` is a node of its own.
     */
    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $receiver = match (true) {
            $node instanceof MethodCall => $node->var,
            $node::class === MethodCallableNode::class => $node->getVar(),
            default => null,
        };
        if (!$receiver instanceof Expr) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if (!$classReflection instanceof ClassReflection) {
            return [];
        }

        // Empty for an untyped or `mixed` receiver, which is not evidence of
        // a violation -- guessing there would turn the rule into noise.
        // Without null first: `?Ledger` is a union, and a union with a member
        // that is no object names no class.
        $receivers = TypeCombinator::removeNull($scope->getType($receiver))->getObjectClassNames();

        // Code in a trait belongs to the module of the trait. There `$this` is
        // the class that uses it, and calling itself is no crossing.
        $trait = $scope->getTraitReflection();
        if ($trait instanceof ClassReflection) {
            return RuleErrors::from($this->analyser->analyse(
                $trait->getName(),
                array_values(array_diff($receivers, [$classReflection->getName()])),
            ));
        }

        return RuleErrors::from($this->analyser->analyse($classReflection->getName(), $receivers));
    }
}
