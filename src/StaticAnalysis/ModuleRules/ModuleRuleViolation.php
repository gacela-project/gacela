<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\ModuleRules;

/**
 * One dependency a rule forbids, and the reason written down for it.
 */
final class ModuleRuleViolation
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $reason,
    ) {
    }
}
