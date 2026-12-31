<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Framework\Attribute\ProvidesScanner;
use ReflectionClass;

use function class_exists;
use function count;
use function implode;
use function sprintf;

/**
 * One `#[Provides]` id declared twice on the same Provider: the last method wins
 * and the others never run.
 *
 * Checked per Provider, because each module resolves through its own container,
 * so two modules may declare the same id.
 */
final class DuplicateProvidedIdCheck implements HealthCheck
{
    /**
     * @param list<AppModule> $modules
     */
    public function __construct(
        private readonly array $modules,
    ) {
    }

    public function name(): string
    {
        return 'duplicate provided ids';
    }

    public function run(): CheckResult
    {
        $warnings = [];
        $declared = 0;

        foreach ($this->modules as $module) {
            $providerClass = $module->providerClass();
            if ($providerClass === null) {
                continue;
            }

            if (!class_exists($providerClass)) {
                continue;
            }

            $methodsById = $this->methodsById($providerClass);
            $declared += count($methodsById);

            foreach ($methodsById as $id => $methods) {
                if (count($methods) < 2) {
                    continue;
                }

                $warnings[] = sprintf(
                    "'%s' is declared %d times on %s (%s) -- only the last one answers",
                    $id,
                    count($methods),
                    $providerClass,
                    implode(', ', $methods),
                );
            }
        }

        if ($warnings !== []) {
            return CheckResult::warn(
                $this->name(),
                $warnings,
                'give each method its own id, or delete the ones that no longer answer',
            );
        }

        return CheckResult::ok($this->name(), sprintf('%d declared id(s), none repeated', $declared));
    }

    /**
     * @param class-string $providerClass
     *
     * @return array<string, list<string>>
     */
    private function methodsById(string $providerClass): array
    {
        $methodsById = [];

        foreach (ProvidesScanner::entriesFor(new ReflectionClass($providerClass)) as $entry) {
            $methodsById[$entry['id']][] = $entry['method']->getName() . '()';
        }

        return $methodsById;
    }
}
