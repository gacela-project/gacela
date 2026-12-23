<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\CheckStatus;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Application\Validate\BindingInspector;
use Gacela\Framework\Container\Container;

use function count;
use function sprintf;
use function str_replace;

/**
 * The bindings of the application, asked what `validate:config` asks of them.
 */
final class BindingTargetCheck implements HealthCheck
{
    /**
     * @param array<array-key, mixed> $bindings
     */
    public function __construct(
        private readonly array $bindings,
        private readonly BindingInspector $inspector = new BindingInspector(),
    ) {
    }

    public function name(): string
    {
        return 'bindings';
    }

    public function run(): CheckResult
    {
        $details = [];
        $isBroken = false;

        /** @var mixed $value */
        foreach ($this->bindings as $key => $value) {
            $finding = $this->inspector->inspect(Container::idOfKey($key), $value);
            if ($finding->status === CheckStatus::Ok) {
                continue;
            }

            $isBroken = $isBroken || $finding->status === CheckStatus::Error;
            $details[] = str_replace('Warning: ', '', $finding->message());
        }

        if ($details === []) {
            return CheckResult::ok($this->name(), sprintf('%d binding(s) name a class that fits', count($this->bindings)));
        }

        $remediation = 'check the class name in addBinding(), and that gacela.php has a `use` line for it; '
            . 'for an interface or another id, use addAlias(); `validate:config` shows what the class extends and implements';

        return $isBroken
            ? CheckResult::error($this->name(), $details, $remediation)
            : CheckResult::warn($this->name(), $details, $remediation);
    }
}
