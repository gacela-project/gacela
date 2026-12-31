<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;

use function count;
use function sprintf;

/**
 * Reports an `appModulePaths` entry that is not a directory. Discovery skips it,
 * so every module check passes without having seen that part of the project.
 *
 * A warning, because an environment may generate the directory. `--strict` turns
 * it into a failure.
 */
final class ModulePathCheck implements HealthCheck
{
    /**
     * @param list<string> $scannedPaths configured entries discovery walked
     * @param list<string> $unscannedPaths configured entries that are not directories
     */
    public function __construct(
        private readonly array $scannedPaths,
        private readonly array $unscannedPaths,
    ) {
    }

    public function name(): string
    {
        return 'module paths';
    }

    public function run(): CheckResult
    {
        if ($this->unscannedPaths === []) {
            return CheckResult::ok(
                $this->name(),
                sprintf('%d configured path(s) scanned', count($this->scannedPaths)),
            );
        }

        $details = [];
        foreach ($this->unscannedPaths as $path) {
            $details[] = sprintf(
                'appModulePaths entry "%s" is not a directory, so nothing under it was scanned',
                $path,
            );
        }

        return CheckResult::warn(
            $this->name(),
            $details,
            'fix the path, or drop the entry, in gacela.php with `GacelaConfig::setAppModulePaths()`',
        );
    }
}
