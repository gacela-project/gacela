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
 *
 * Every other check starts from the modules that *were* found, so a module that
 * was never found is invisible to all of them. `list:modules` says "no modules
 * found" and names the cause only when nothing at all was discovered -- one
 * broken Facade in fifty leaves forty-nine modules and silence.
 *
 * Reported as a warning rather than an error because `Facade` is an ordinary
 * word: a project using Gacela beside a framework with its own facades has
 * classes ending in it that were never meant to be modules. `--strict` fails
 * the run for a project that wants it to. A file that PHP cannot parse is an
 * error: it is wrong whatever it was meant to be.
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
