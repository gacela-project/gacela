<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

/**
 * A file named like a Facade that produced no module.
 *
 * Discovery accepts a module by asking whether the class descends from
 * `AbstractFacade`, and both ways of failing that question are silent: a class
 * PHP cannot load is skipped, and one that loads but extends something else is
 * skipped too. Either way the file sits on disk looking like a module, and the
 * only symptom is a module missing from `list:modules`, `doctor`, `debug:graph`
 * and `cache:warm` alike.
 */
final class UndiscoveredFacadeFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $className,
        public readonly UndiscoveredFacadeProblem $problem,
        public readonly string $reason = '',
        public readonly bool $isInTests = false,
    ) {
    }

    /**
     * Whether PHP says why there is no class, so nobody has to search.
     */
    public function isExplained(): bool
    {
        return $this->reason !== '';
    }

    /**
     * No project is right with one of these, unless a test keeps it.
     */
    public function isBroken(): bool
    {
        return $this->problem === UndiscoveredFacadeProblem::SyntaxError && !$this->isInTests;
    }

    public function describe(): string
    {
        return $this->problem === UndiscoveredFacadeProblem::NotAFacade
            ? $this->className . ' — does not extend AbstractFacade'
            : $this->className . ' — php cannot load this class' . ($this->isExplained() ? ': ' . $this->reason : '');
    }
}
