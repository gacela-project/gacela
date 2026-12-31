<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use function count;

final class ConstructorInspection
{
    /**
     * @param class-string $className
     * @param list<ParameterInspection> $parameters
     */
    public function __construct(
        public readonly string $className,
        public readonly bool $hasConstructor,
        public readonly array $parameters,
    ) {
    }

    public function resolvableCount(): int
    {
        return count($this->filterByResolvable(true));
    }

    public function unresolvableCount(): int
    {
        return count($this->filterByResolvable(false));
    }

    public function isFullyResolvable(): bool
    {
        return $this->unresolvableCount() === 0;
    }

    /**
     * Parameters the container cannot satisfy. {@see unresolvableCount()} also
     * counts the ones the inspector does not read, such as union types.
     */
    public function faultCount(): int
    {
        $faults = 0;

        foreach ($this->parameters as $parameter) {
            if ($parameter->status->isFault()) {
                ++$faults;
            }
        }

        return $faults;
    }

    /**
     * Parameters the inspector does not read, reported so a clean run does not look
     * as if everything was checked.
     */
    public function notInspectedCount(): int
    {
        $notInspected = 0;

        foreach ($this->parameters as $parameter) {
            if ($parameter->status->isNotInspected()) {
                ++$notInspected;
            }
        }

        return $notInspected;
    }

    /**
     * @return list<ParameterInspection>
     */
    public function unresolvableParameters(): array
    {
        return $this->filterByResolvable(false);
    }

    /**
     * @return list<ParameterInspection>
     */
    private function filterByResolvable(bool $resolvable): array
    {
        $result = [];
        foreach ($this->parameters as $parameter) {
            if ($parameter->isResolvable() === $resolvable) {
                $result[] = $parameter;
            }
        }

        return $result;
    }
}
