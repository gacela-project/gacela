<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;

use function count;
use function sprintf;

/**
 * Whether the config paths a project declared match a file. A mistyped path
 * bootstraps without an error, and the first read of a key fails with a message
 * about the key. {@see ConfigSchemaCheck} only sees this with a declared schema.
 */
final class ConfigSourceCheck implements HealthCheck
{
    /**
     * @param list<string> $unmatchedPatterns declared config patterns that matched no file
     * @param int $declaredCount how many config paths the project declared in total
     */
    public function __construct(
        private readonly array $unmatchedPatterns,
        private readonly int $declaredCount,
    ) {
    }

    public function name(): string
    {
        return 'config sources';
    }

    public function run(): CheckResult
    {
        if ($this->declaredCount === 0) {
            return CheckResult::ok($this->name(), 'no config paths declared — nothing to load');
        }

        if ($this->unmatchedPatterns === []) {
            return CheckResult::ok(
                $this->name(),
                sprintf('%d declared config path(s) match files', $this->declaredCount),
            );
        }

        return CheckResult::warn(
            $this->name(),
            array_map(
                static fn (string $pattern): string => sprintf('%s matches no file', $pattern),
                $this->unmatchedPatterns,
            ),
            sprintf(
                '%d of %d declared config path(s) load nothing, so every value they were meant to provide is missing. Correct the path passed to addAppConfig(), or drop it.',
                count($this->unmatchedPatterns),
                $this->declaredCount,
            ),
        );
    }
}
