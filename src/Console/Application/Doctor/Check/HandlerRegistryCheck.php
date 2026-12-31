<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Framework\Container\Container;

use function class_exists;
use function is_a;
use function sprintf;

/**
 * Reports a handler registered under a key that cannot satisfy its registry.
 *
 * `LazyHandlerRegistry` resolves a key on first access. A missing class then
 * fails with a `TypeError` in the consumer, and one that does not implement the
 * contract is handed back without an error.
 */
final class HandlerRegistryCheck implements HealthCheck
{
    /**
     * The contract key is a plain string, not a `class-string`: a project can
     * name one that does not exist, and saying so is one of the findings.
     *
     * @param array<string, array<array-key, class-string>> $handlerRegistries contract => key => handler
     */
    public function __construct(
        private readonly array $handlerRegistries,
    ) {
    }

    public function name(): string
    {
        return 'handler registries';
    }

    public function run(): CheckResult
    {
        $problems = [];
        $checked = 0;

        foreach ($this->handlerRegistries as $contract => $handlers) {
            foreach ($handlers as $key => $handler) {
                ++$checked;

                $problem = $this->problemWith($handler, Container::idOfKey($contract), $key);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }

        if ($problems !== []) {
            return CheckResult::error(
                $this->name(),
                $problems,
                'a registry resolves a key on first lookup, so this would otherwise surface '
                . 'wherever that key is first asked for rather than where it was registered',
            );
        }

        if ($checked === 0) {
            return CheckResult::ok($this->name(), 'no handler registries registered');
        }

        return CheckResult::ok($this->name(), sprintf('%d handler(s) satisfy their registry', $checked));
    }

    /**
     * The key is named in every finding, because the same class can be registered
     * under several keys.
     *
     * @param class-string $handler
     */
    private function problemWith(string $handler, string $contract, string|int $key): ?string
    {
        if (!ScannedClass::exists($handler) || !class_exists($handler, false)) {
            return sprintf('%s — registered as "%s" in the "%s" registry, and no such class exists', $handler, $key, $contract);
        }

        if (!ScannedClass::exists($contract)) {
            return sprintf('%s — the "%s" registry names a contract that does not exist', $handler, $contract);
        }

        if (!is_a($handler, $contract, true)) {
            return sprintf('%s — registered as "%s" in the "%s" registry and does not implement it', $handler, $key, $contract);
        }

        return null;
    }
}
