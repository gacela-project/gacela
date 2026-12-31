<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

/**
 * The class under analysis, as much of it as the rules need, in terms both PHPStan
 * and Psalm can answer. Everything else a rule reads comes from the php-parser AST,
 * so each rule exists once.
 */
interface AnalysedClassInterface
{
    /**
     * The fully qualified name. The short name the AST node carries does not say which
     * module a class is in.
     */
    public function name(): string;

    public function extendsClass(string $parent): bool;

    /**
     * @return list<string> fully qualified names of the interfaces implemented,
     *                      inherited ones included
     */
    public function interfaceNames(): array;

    /**
     * @param string $interface one of {@see interfaceNames()}; anything else
     *                          answers false rather than throwing, because a
     *                          rule asking about an interface the class does not
     *                          implement has already made its decision
     */
    public function interfaceHasMethod(string $interface, string $method): bool;
}
