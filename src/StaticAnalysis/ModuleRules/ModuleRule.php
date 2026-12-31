<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\ModuleRules;

use Gacela\StaticAnalysis\NamespaceMatch;

/**
 * One declared boundary. `deny` names the forbidden dependencies and permits the
 * rest; `allow` names the only permitted ones. A module cannot have both.
 */
final class ModuleRule
{
    /**
     * @param list<string> $namespaces  what the rule names -- forbidden, or exclusively permitted
     * @param bool         $isAllowList which of the two the list means
     */
    private function __construct(
        public readonly string $from,
        private readonly array $namespaces,
        private readonly bool $isAllowList,
        public readonly string $reason,
    ) {
    }

    /**
     * @param list<string> $namespaces
     */
    public static function deny(string $from, array $namespaces, string $reason): self
    {
        return new self($from, $namespaces, false, $reason);
    }

    /**
     * @param list<string> $namespaces an empty list is meaningful: a module that
     *                                 may reach nothing outside itself
     */
    public static function allow(string $from, array $namespaces, string $reason): self
    {
        return new self($from, $namespaces, true, $reason);
    }

    /**
     * Submodules included: a rule about `App\Payment` governs
     * `App\Payment\Refunds`, which is part of the same module tree.
     */
    public function governs(string $module): bool
    {
        return NamespaceMatch::covers($this->from, $module);
    }

    public function forbids(string $module): bool
    {
        if (!$this->isAllowList) {
            return NamespaceMatch::anyCovers($this->namespaces, $module);
        }

        // Reaching deeper into the declaring module's own tree is not a
        // dependency the rule is about; an allow list names what is *outside*.
        if (NamespaceMatch::covers($this->from, $module)) {
            return false;
        }

        return !NamespaceMatch::anyCovers($this->namespaces, $module);
    }

    /**
     * @return list<string>
     */
    public function namespaces(): array
    {
        return [$this->from, ...$this->namespaces];
    }
}
