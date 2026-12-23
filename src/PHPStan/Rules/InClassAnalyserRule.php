<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Rules;

use Gacela\StaticAnalysis\ClassAnalyserInterface;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Node\InTraitNode;
use PHPStan\Rules\Rule;

/**
 * Adapts a {@see ClassAnalyserInterface} to PHPStan: hand the analyser the
 * original AST node and the class it belongs to, then map what comes back.
 *
 * Each rule stays a class of its own because that is how a consumer registers
 * and suppresses it -- only the adapting is shared.
 *
 * @implements Rule<Stmt>
 *
 * @internal
 */
abstract class InClassAnalyserRule implements Rule
{
    /**
     * @param bool $alsoTraits for a rule about what a source names: PHPStan
     *                         hands the class over without the body of its
     *                         traits, so moving the code there hid it
     */
    public function __construct(
        private readonly ClassAnalyserInterface $analyser,
        private readonly bool $alsoTraits = false,
    ) {
    }

    final public function getNodeType(): string
    {
        return $this->alsoTraits ? Stmt::class : InClassNode::class;
    }

    final public function processNode(Node $node, Scope $scope): array
    {
        if ($node::class === InTraitNode::class) {
            // Judged as the trait, not as the class that uses it: the module
            // that owns the source is the one that names the other.
            return RuleErrors::from($this->analyser->analyse(
                $node->getOriginalNode(),
                new ReflectionAnalysedClass($node->getTraitReflection()),
            ));
        }

        if ($node::class !== InClassNode::class) {
            return [];
        }

        // InClassNode carries the reflection itself, and non-nullably: there is
        // no such thing as being inside a class without one. Reaching through
        // the scope instead bought a null check that could never be true.
        return RuleErrors::from($this->analyser->analyse(
            $node->getOriginalNode(),
            new ReflectionAnalysedClass($node->getClassReflection()),
        ));
    }
}
