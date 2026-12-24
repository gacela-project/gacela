<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\HaltCompiler;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

/**
 * A rule that is off. PHPStan asks a rule only about the kind of node it names,
 * and `__halt_compiler()` is in hardly any file, so this costs nothing.
 *
 * @implements Rule<HaltCompiler>
 */
final class RuleForNothing implements Rule
{
    public function getNodeType(): string
    {
        return HaltCompiler::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return [];
    }
}
