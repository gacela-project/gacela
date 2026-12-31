<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Closure;
use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\AllAppModules\PillarResolutionFailure;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use Gacela\Framework\Config\GacelaConfigBuilder\SuffixTypesBuilder;
use ReflectionClass;
use Throwable;

use function array_unique;
use function array_values;
use function basename;
use function class_exists;
use function dirname;
use function is_file;
use function preg_replace;
use function sprintf;
use function trim;

/**
 * Reports a pillar file that is on disk and resolved to nothing, which
 * `list:modules` and `debug:module` show as a missing pillar.
 *
 * There are two causes: a namespace that does not match the psr-4 prefix, or a
 * constructor that throws, for example for an unbound interface. What was thrown
 * is named on the line.
 *
 * `FilenameMismatchCheck` does not see either, because the class name matches
 * the filename.
 *
 * @psalm-import-type SuffixTypes from SuffixTypesBuilder
 */
final class UnresolvedPillarFileCheck implements HealthCheck
{
    /** @var Closure(class-string):?string */
    private readonly Closure $fileResolver;

    /**
     * @param list<AppModule> $modules
     * @param SuffixTypes $suffixTypes kind => suffixes; a project-declared kind is an ordinary key
     * @param null|Closure(class-string):?string $fileResolver resolves a class-name to its source file path
     */
    public function __construct(
        private readonly array $modules,
        private readonly array $suffixTypes = [],
        ?Closure $fileResolver = null,
    ) {
        $this->fileResolver = $fileResolver ?? static function (string $className): ?string {
            /** @var class-string $className the caller passes a resolved Facade */
            $file = (new ReflectionClass($className))->getFileName();

            return $file === false ? null : $file;
        };
    }

    public function name(): string
    {
        return 'unresolved pillar files';
    }

    public function run(): CheckResult
    {
        $details = [];
        $everyOneExplained = true;

        foreach ($this->modules as $module) {
            foreach ($this->unresolvedFilesOf($module) as $unresolved) {
                $details[] = $unresolved['detail'];
                $everyOneExplained = $everyOneExplained && $unresolved['explained'];
            }
        }

        if ($details === []) {
            return CheckResult::ok($this->name(), 'every pillar file on disk resolved');
        }

        return CheckResult::error($this->name(), $details, $this->remediationFor($everyOneExplained));
    }

    /**
     * One remediation is printed for the whole finding. The namespace tip is only
     * left out when every line has a reason and every class loads.
     */
    private function remediationFor(bool $everyOneExplained): string
    {
        if ($everyOneExplained) {
            return 'the class loads, so the `namespace` and the psr-4 prefix are not the problem '
                . '— fix the failure named on each line';
        }

        return 'the file is there and nothing can load it — check the `namespace` declaration '
            . 'matches the psr-4 prefix for its directory, then `composer dump-autoload`';
    }

    /**
     * @return list<array{detail: string, explained: bool}>
     */
    private function unresolvedFilesOf(AppModule $module): array
    {
        $directory = $this->directoryOf($module);
        if ($directory === null) {
            return [];
        }

        $unresolved = [];

        // Not the Facade: without one there is no module, and
        // UndiscoveredFacadeCheck reports that.
        $pillars = [
            ResolvableTypes::FACTORY => $module->factoryClass(),
            ResolvableTypes::CONFIG => $module->configClass(),
            ResolvableTypes::PROVIDER => $module->providerClass(),
        ];

        foreach ($pillars as $kind => $resolved) {
            if ($resolved !== null) {
                continue;
            }

            $failure = $module->resolutionFailure($kind);

            foreach ($this->candidateFilesFor($module, $directory, $kind) as $file) {
                if (!is_file($file)) {
                    continue;
                }

                $unresolved[] = [
                    'detail' => sprintf(
                        '%s — %s is on disk and no %s resolved%s',
                        $module->fullModuleName(),
                        basename($file),
                        $kind,
                        $this->reasonFor($failure),
                    ),
                    'explained' => $failure instanceof PillarResolutionFailure
                        && $this->classLoads($module, $file),
                ];
            }
        }

        return $unresolved;
    }

    /**
     * The thrown class and message on one line, because
     * `DependencyNotFoundException` spans five.
     */
    private function reasonFor(?PillarResolutionFailure $failure): string
    {
        if (!$failure instanceof PillarResolutionFailure) {
            return '';
        }

        return sprintf(': %s: %s', $failure->exceptionClass, trim((string)preg_replace('/\s+/', ' ', $failure->message)));
    }

    /**
     * Whether the class the file should declare can be loaded, which tells a wrong
     * namespace from a class that loads and then fails to build.
     */
    private function classLoads(AppModule $module, string $file): bool
    {
        $className = $module->fullModuleName() . '\\' . basename($file, '.php');

        try {
            return class_exists($className);
        } catch (Throwable) {
            // PHP throws again for a file it cannot compile. The reason is already
            // on the detail line, and the namespace tip is the right one here.
            return false;
        }
    }

    /**
     * The names the scaffolder writes for this kind: `BlogFactory.php`, and
     * `Factory.php` for a `--short-name` module, under every configured suffix.
     *
     * @return list<string>
     */
    private function candidateFilesFor(AppModule $module, string $directory, string $kind): array
    {
        $files = [];

        foreach ($this->suffixesOf($kind) as $suffix) {
            $files[] = $directory . DIRECTORY_SEPARATOR . $module->moduleName() . $suffix . '.php';
            $files[] = $directory . DIRECTORY_SEPARATOR . $suffix . '.php';
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private function suffixesOf(string $kind): array
    {
        // Only the three built-in pillar kinds reach here.
        $suffixes = ResolvableTypes::BUILT_IN[$kind];

        foreach ($this->suffixTypes[$kind] ?? [] as $suffix) {
            $suffixes[] = $suffix;
        }

        return array_values(array_unique($suffixes));
    }

    private function directoryOf(AppModule $module): ?string
    {
        $facadeFile = ($this->fileResolver)($module->facadeClass());

        return $facadeFile === null ? null : dirname($facadeFile);
    }
}
