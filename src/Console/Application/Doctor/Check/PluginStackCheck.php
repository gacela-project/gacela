<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\ClassLoading\ScannedClass;

use function class_exists;
use function is_a;
use function sprintf;

/**
 * Reports a plugin that does not exist or does not implement its stack's
 * contract. `LazyPluginStack` refuses both, but only when the stack is first
 * resolved, which may be in production.
 */
final class PluginStackCheck implements HealthCheck
{
    /**
     * @param array<class-string, list<class-string>> $pluginStacks contract => the plugins registered under it
     */
    public function __construct(
        private readonly array $pluginStacks,
    ) {
    }

    public function name(): string
    {
        return 'plugin stacks';
    }

    public function run(): CheckResult
    {
        $problems = [];
        $checked = 0;

        foreach ($this->pluginStacks as $contract => $plugins) {
            foreach ($plugins as $plugin) {
                ++$checked;

                $problem = $this->problemWith($plugin, $contract);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }

        if ($problems !== []) {
            return CheckResult::error(
                $this->name(),
                $problems,
                'a plugin stack resolves on first use, so this would otherwise surface '
                . 'wherever the stack is first iterated rather than where it was registered',
            );
        }

        if ($checked === 0) {
            return CheckResult::ok($this->name(), 'no plugin stacks registered');
        }

        return CheckResult::ok($this->name(), sprintf('%d plugin(s) satisfy their stack', $checked));
    }

    /**
     * A missing class is reported first: the container answers `null` for it, which
     * would read as "does not implement" the contract.
     *
     * @param class-string $plugin
     * @param class-string $contract
     */
    private function problemWith(string $plugin, string $contract): ?string
    {
        if (!ScannedClass::exists($plugin) || !class_exists($plugin, false)) {
            return sprintf('%s — registered in the "%s" stack, and no such class exists', $plugin, $contract);
        }

        if (!ScannedClass::exists($contract)) {
            return sprintf('%s — the "%s" stack names a contract that does not exist', $plugin, $contract);
        }

        if (!is_a($plugin, $contract, true)) {
            return sprintf('%s — registered in the "%s" stack and does not implement it', $plugin, $contract);
        }

        return null;
    }
}
