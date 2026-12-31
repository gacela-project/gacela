<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeFile;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeProblem;

use function array_keys;
use function array_map;
use function count;
use function implode;
use function sprintf;

/**
 * Reports a file named like a Facade that discovery did not turn into a module.
 * Every other check only sees the modules that were found.
 *
 * A warning, because `Facade` is an ordinary word and the class may not be a
 * module; `--strict` turns it into a failure. A file that PHP cannot parse is an
 * error.
 */
final class UndiscoveredFacadeCheck implements HealthCheck
{
    /**
     * @param list<UndiscoveredFacadeFile> $undiscovered
     */
    public function __construct(
        private readonly array $undiscovered,
    ) {
    }

    public function name(): string
    {
        return 'undiscovered facades';
    }

    public function run(): CheckResult
    {
        if ($this->undiscovered === []) {
            return CheckResult::ok($this->name(), 'every Facade-named file resolves to a module');
        }

        $details = [];
        $isBroken = false;
        foreach ($this->undiscovered as $facade) {
            $details[] = sprintf('%s (%s)', $facade->describe(), $facade->path);
            $isBroken = $isBroken || $facade->isBroken();
        }

        return $isBroken
            ? CheckResult::error($this->name(), $details, $this->remediation())
            : CheckResult::warn($this->name(), $details, $this->remediation());
    }

    /**
     * Each kind of finding has its own fix. With more than one kind, each fix
     * says which lines it is for.
     */
    private function remediation(): string
    {
        $fixes = [];
        foreach ($this->undiscovered as $facade) {
            [$lines, $fix] = match ($facade->problem) {
                UndiscoveredFacadeProblem::SyntaxError, UndiscoveredFacadeProblem::Failed => ['an error on the line', 'fix it in that file'],
                UndiscoveredFacadeProblem::DeclaresOthers => ['other classes in the file', 'give the class and its file the same name'],
                UndiscoveredFacadeProblem::NotLoadable => ['no reason on the line', 'check the psr-4 prefix covers the directory and the namespace declaration '
                    . 'matches the path, then `composer dump-autoload`'],
                UndiscoveredFacadeProblem::NotAFacade => ['no AbstractFacade', 'extend AbstractFacade, or rename the class if it was never meant to be a module'],
            };
            $fixes[$lines] = $fix;
        }

        return count($fixes) === 1 ? implode('', $fixes) : implode('; ', array_map(
            static fn (string $lines, string $fix): string => $lines . ': ' . $fix,
            array_keys($fixes),
            $fixes,
        ));
    }
}
