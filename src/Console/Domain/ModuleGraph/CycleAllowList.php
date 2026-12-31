<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ModuleGraph;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function sort;

/**
 * The module cycles a reviewer has accepted, and the reason for each. An allowance
 * that no longer matches a real cycle is reported too.
 */
final class CycleAllowList
{
    /**
     * @param list<array{modules: list<string>, reason: string}> $entries
     */
    private function __construct(
        private readonly array $entries,
    ) {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Whatever `json_decode()` produced: the file is written by the user, so its shape
     * is not known yet.
     *
     * @param array<array-key, mixed> $decoded
     */
    public static function fromDecodedJson(array $decoded): self
    {
        // The file's shape first, or a wrong shape would be reported as a wrong
        // entry.
        if (!array_is_list($decoded)) {
            // Keys as decoded: a JSON object gives strings, and `{"0": …, "2": …}`
            // gives ints, which are as worth naming and print the same.
            throw MalformedCycleAllowListException::notAListOfEntries(array_keys($decoded));
        }

        $entries = [];
        $position = 0;

        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                throw MalformedCycleAllowListException::entryIsNotAnObject($position);
            }

            $modules = self::stringList($entry['modules'] ?? null);
            if (count($modules) < 2) {
                throw MalformedCycleAllowListException::missingModules($position);
            }

            $reason = $entry['reason'] ?? null;
            if (!is_string($reason) || $reason === '') {
                throw MalformedCycleAllowListException::missingReason($position);
            }

            sort($modules);
            $entries[] = ['modules' => $modules, 'reason' => $reason];
            ++$position;
        }

        return new self($entries);
    }

    /**
     * @param list<list<string>> $cycles
     */
    public function check(array $cycles): CycleCheckResult
    {
        $undeclared = [];
        foreach ($cycles as $cycle) {
            if (!$this->allows($cycle)) {
                $undeclared[] = $cycle;
            }
        }

        $stale = [];
        foreach ($this->entries as $entry) {
            if (!in_array($entry['modules'], $cycles, true)) {
                $stale[] = $entry['modules'];
            }
        }

        return new CycleCheckResult($undeclared, $stale);
    }

    /**
     * @param list<string> $cycle
     */
    public function reasonFor(array $cycle): ?string
    {
        foreach ($this->entries as $entry) {
            if ($entry['modules'] === $cycle) {
                return $entry['reason'];
            }
        }

        return null;
    }

    /**
     * @param list<string> $cycle
     */
    private function allows(array $cycle): bool
    {
        return $this->reasonFor($cycle) !== null;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $strings = [];

        /** @var mixed $item */
        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }
}
