<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\IdeMeta;

/**
 * What `getProvidedDependency()` answers for each string id an application
 * registers, and which ids have no single answer.
 */
final class ProvidedDependencyMap
{
    /**
     * @param array<string, class-string> $entries id => the class it resolves to
     * @param array<string, list<class-string>> $ambiguous id => every class claiming it
     */
    public function __construct(
        private readonly array $entries = [],
        private readonly array $ambiguous = [],
    ) {
    }

    /**
     * @return array<string, class-string>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Ids two providers register with different types. They are reported and not
     * emitted: the editor map covers the whole application, while each module reads
     * its own container, so one entry would be wrong in one of the modules.
     *
     * @return array<string, list<class-string>>
     */
    public function ambiguous(): array
    {
        return $this->ambiguous;
    }
}
