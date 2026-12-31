<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use PhpParser\Node\Stmt\ClassMethod;

/**
 * A rule that judges one method rather than the class around it.
 */
interface MethodAnalyserInterface
{
    /**
     * @return list<Violation>
     */
    public function analyse(ClassMethod $method, AnalysedClassInterface $class): array;
}
