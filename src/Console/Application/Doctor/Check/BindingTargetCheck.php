<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\CheckStatus;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Application\Validate\BindingInspector;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Framework\Container\Container;
use ReflectionClass;

use function class_exists;
use function count;
use function in_array;
use function sprintf;
use function str_replace;

/**
 * The bindings of the application, asked what `validate:config` asks of them.
 *
 * An error is one that answers with null. Where the application runs without
 * the binding, a build that passed must not start to fail.
 */
final class BindingTargetCheck implements HealthCheck
{
    /**
     * @param array<array-key, mixed> $bindings
     * @param list<string> $storedIds ids that a service or an alias answers, so nobody reads a binding under them
     */
    public function __construct(
        private readonly array $bindings,
        private readonly array $storedIds = [],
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
            $id = Container::idOfKey($key);
            if (in_array($id, $this->storedIds, true)) {
                continue;
            }

            $finding = $this->inspector->inspect($id, $value);
            if ($finding->status === CheckStatus::Ok) {
                continue;
            }

            $detail = str_replace('Warning: ', '', $finding->message());
            if ($finding->label === BindingInspector::NO_SUCH_CLASS && $this->isBuiltWithoutABinding($id)) {
                $details[] = sprintf('%s. The container builds %s itself instead', $detail, $id);
                continue;
            }

            $isBroken = $isBroken || $finding->status === CheckStatus::Error;
            $details[] = $detail;
        }

        if ($details === []) {
            return CheckResult::ok($this->name(), sprintf('%d binding(s), none that cannot work', count($this->bindings)));
        }

        $remediation = 'check the class name in addBinding(), and that gacela.php has a `use` line for it. '
            . 'An interface or another id needs addAlias(), and a class that Composer does not load needs a closure';

        return $isBroken
            ? CheckResult::error($this->name(), $details, $remediation)
            : CheckResult::warn($this->name(), $details, $remediation);
    }

    private function isBuiltWithoutABinding(string $id): bool
    {
        return ScannedClass::exists($id) && class_exists($id, false) && (new ReflectionClass($id))->isInstantiable();
    }
}
