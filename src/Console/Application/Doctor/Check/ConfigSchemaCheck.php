<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Framework\Config\Schema\ConfigSchema;

use function count;
use function sprintf;

/**
 * The declared configuration schema, checked against this environment. A missing
 * key is an error, because whatever reads it would fail.
 */
final class ConfigSchemaCheck implements HealthCheck
{
    /**
     * @param array<array-key, mixed> $values the merged configuration, as this
     *                                     environment sees it
     */
    public function __construct(
        private readonly ConfigSchema $schema,
        private readonly array $values,
    ) {
    }

    public function name(): string
    {
        return 'config schema';
    }

    public function run(): CheckResult
    {
        if ($this->schema->isEmpty()) {
            return CheckResult::ok($this->name(), 'no schema declared — nothing to check');
        }

        $violations = $this->schema->violations($this->values);
        if ($violations === []) {
            return CheckResult::ok($this->name(), sprintf(
                '%d declared key(s), all satisfied',
                count($this->schema->declaredKeys()),
            ));
        }

        $details = [];
        foreach ($violations as $violation) {
            $details[] = $violation->message;
        }

        return CheckResult::error(
            $this->name(),
            $details,
            'Provide the missing keys for this environment, or change what gacela.php declares.',
        );
    }
}
