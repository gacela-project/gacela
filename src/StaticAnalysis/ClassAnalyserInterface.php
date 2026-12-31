<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use PhpParser\Node\Stmt\ClassLike;

/**
 * A rule that judges a class as a whole.
 */
interface ClassAnalyserInterface
{
    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array;
}
