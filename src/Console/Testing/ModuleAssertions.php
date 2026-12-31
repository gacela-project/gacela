<?php

declare(strict_types=1);

namespace Gacela\Console\Testing;

use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\ModuleGraph\CycleAllowList;
use Gacela\Console\Domain\ModuleGraph\ModuleGraphBuilder;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleSet;
use Gacela\StaticAnalysis\NamespaceMatch;
use JsonException;
use PHPUnit\Framework\Assert;
use ReflectionClass;

use function array_keys;
use function array_map;
use function class_exists;
use function count;
use function file_get_contents;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_file;
use function json_decode;
use function ltrim;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * The module boundary assertions, for a PHPUnit test of any base class.
 *
 * ```php
 * self::assertModuleDependsOnlyOn(InvoiceFacade::class, [BillingFacade::class]);
 * self::assertNoModuleCycles(__DIR__ . '/allowed-cycles.json');
 * self::assertModuleRulesHold(__DIR__ . '/module-rules.json');
 * ```
 *
 * They read the same graph as `debug:graph --check`, so the test suite and CI
 * agree. The application must be bootstrapped first, and `setAppModulePaths()`
 * applies as it does on the command line.
 *
 * This trait is not in `Gacela\Framework`, which must not reference
 * `Gacela\Console`.
 * {@see \Gacela\Framework\Testing\GacelaTestCase::bootstrapModule()} tests a
 * module on its own.
 */
trait ModuleAssertions
{
    /**
     * Assert that a module's dependencies are all covered by the given list.
     *
     * Name a module by any class directly in its namespace, usually its Facade, or by
     * the namespace. An allowance may name a namespace that holds several modules. A
     * module the running configuration does not scan fails.
     *
     * @param list<string> $allowedModules facade classes or module namespaces
     */
    protected static function assertModuleDependsOnlyOn(string $module, array $allowedModules): void
    {
        $modules = self::gacelaAppModules();
        $graph = (new ModuleGraphBuilder())->build($modules);
        $namespace = self::gacelaNamespaceOf($module);

        if (!isset($graph[$namespace])) {
            Assert::fail(self::gacelaUnknownModuleReport($module, $namespace, array_keys($graph)));
        }

        $allowed = array_map(self::gacelaNamespaceOf(...), $allowedModules);

        $findings = [];
        $report = sprintf(
            "\"%s\" may depend only on:\n%s\n",
            $namespace,
            $allowed === [] ? '  (nothing)' : self::gacelaBulletList($allowed),
        );

        foreach ($graph[$namespace] as $dependency) {
            if (NamespaceMatch::anyCovers($allowed, $dependency)) {
                continue;
            }

            $finding = $namespace . ' -> ' . $dependency;
            $findings[] = $finding;
            $report .= "\n✗ " . $finding . "\n" . self::gacelaImportsBehind($modules, $namespace, $dependency);
        }

        Assert::assertSame([], $findings, $report);
    }

    /**
     * Assert that the module graph holds no dependency cycle nobody reviewed.
     *
     * The optional file is the one `debug:graph --check --allowed-cycles` reads: a
     * list of entries, each with a `modules` list and a `reason`. An allowance whose
     * cycle no longer exists fails too.
     */
    protected static function assertNoModuleCycles(string $allowedCyclesFile = ''): void
    {
        $modules = self::gacelaAppModules();
        $graph = (new ModuleGraphBuilder())->build($modules);

        $cycles = self::gacelaConsole()->detectModuleCycles($graph);
        $result = self::gacelaCycleAllowList($allowedCyclesFile)->check($cycles);

        $findings = [];
        $report = sprintf(
            "%d undeclared module dependency cycle(s), %d allowance(s) that no longer apply.\n",
            count($result->undeclaredCycles),
            count($result->staleAllowances),
        );

        foreach ($result->undeclaredCycles as $cycle) {
            $finding = 'Dependency cycle: ' . implode(' -> ', $cycle);
            $findings[] = $finding;
            $report .= "\n✗ " . $finding . "\n" . self::gacelaImportsWithin($modules, $graph, $cycle);
        }

        foreach ($result->staleAllowances as $cycle) {
            $finding = 'Allowed cycle no longer exists: ' . implode(' -> ', $cycle);
            $findings[] = $finding;
            $report .= "\n✗ " . $finding . ". Remove it from the allow list.\n";
        }

        Assert::assertSame([], $findings, $report);
    }

    /**
     * Assert that the declared module rules hold. The file is the one
     * `debug:graph --check --rules` and the PHPStan and Psalm rules read.
     */
    protected static function assertModuleRulesHold(string $rulesFile): void
    {
        $modules = self::gacelaAppModules();
        $graph = (new ModuleGraphBuilder())->build($modules);

        $result = self::gacelaConsole()->checkModuleRules($graph, ModuleRuleSet::fromFile($rulesFile));

        $findings = [];
        $report = sprintf(
            "%d forbidden dependency(ies), %d rule(s) governing nothing.\n",
            count($result->violations),
            count($result->unknownNamespaces),
        );

        foreach ($result->violations as $violation) {
            $finding = sprintf('Forbidden dependency: %s -> %s', $violation->from, $violation->to);
            $findings[] = $finding;
            $report .= sprintf("\n✗ %s (%s)\n", $finding, $violation->reason)
                . self::gacelaImportsBehind($modules, $violation->from, $violation->to);
        }

        foreach ($result->unknownNamespaces as $namespace) {
            $finding = sprintf('Module rule governs nothing: %s', $namespace);
            $findings[] = $finding;
            $report .= sprintf("\n✗ %s matches no module. Remove the rule, or fix the namespace.\n", $finding);
        }

        Assert::assertSame([], $findings, $report);
    }

    /**
     * The modules the running configuration declares, exactly as the console
     * finds them.
     *
     * @return list<AppModule>
     */
    private static function gacelaAppModules(): array
    {
        return self::gacelaConsole()->findAllAppModules();
    }

    private static function gacelaConsole(): ConsoleFacade
    {
        return new ConsoleFacade();
    }

    /**
     * The module a caller named: the namespace of the class, when it is one, and
     * otherwise the string itself. A class in a subnamespace gives a namespace that is
     * not in the graph, and the assertion fails on that.
     */
    private static function gacelaNamespaceOf(string $module): string
    {
        $name = ltrim($module, '\\');

        return class_exists($name) || interface_exists($name, false)
            ? (new ReflectionClass($name))->getNamespaceName()
            : $name;
    }

    /**
     * @param list<string> $knownModules
     */
    private static function gacelaUnknownModuleReport(string $module, string $namespace, array $knownModules): string
    {
        return sprintf(
            "\"%s\" is not a module of the bootstrapped application: no module has the namespace \"%s\".\n"
            . "Name a module by its Facade class or by its namespace, and check the bootstrap's setAppModulePaths().\n"
            . "The scan found:\n%s",
            $module,
            $namespace,
            self::gacelaBulletList($knownModules),
        );
    }

    /**
     * The imports that write the edges inside one cycle.
     *
     * @param list<AppModule>             $modules
     * @param array<string, list<string>> $graph
     * @param list<string>                $cycle
     */
    private static function gacelaImportsWithin(array $modules, array $graph, array $cycle): string
    {
        $lines = '';

        foreach ($cycle as $from) {
            foreach ($graph[$from] ?? [] as $to) {
                if (in_array($to, $cycle, true)) {
                    $lines .= self::gacelaImportsBehind($modules, $from, $to);
                }
            }
        }

        return $lines;
    }

    /**
     * The `use` statements behind one edge, each as `file:line`. The graph does not
     * see a fully qualified name written inline or a class-string in configuration,
     * so neither appears here.
     *
     * @param list<AppModule> $modules
     */
    private static function gacelaImportsBehind(array $modules, string $from, string $to): string
    {
        $module = self::gacelaModuleNamed($modules, $from);
        if (!$module instanceof AppModule) {
            return '';
        }

        $lines = '';
        foreach ((new ModuleGraphBuilder())->importsPointingInto($module, $to, $modules) as $import) {
            $lines .= sprintf("    %s:%d  use %s;\n", $import['file'], $import['line'], $import['import']);
        }

        return $lines;
    }

    /**
     * @param list<AppModule> $modules
     */
    private static function gacelaModuleNamed(array $modules, string $namespace): ?AppModule
    {
        foreach ($modules as $module) {
            if ($module->fullModuleName() === $namespace) {
                return $module;
            }
        }

        return null;
    }

    private static function gacelaCycleAllowList(string $path): CycleAllowList
    {
        if ($path === '') {
            return CycleAllowList::empty();
        }

        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw ModuleAssertionException::unreadableFile($path, 'allowed cycles');
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw ModuleAssertionException::invalidJson($path, 'allowed cycles', $jsonException->getMessage(), $jsonException);
        }

        if (!is_array($decoded)) {
            throw ModuleAssertionException::notAListOfEntries($path, 'allowed cycles');
        }

        return CycleAllowList::fromDecodedJson($decoded);
    }

    /**
     * @param list<string> $items
     */
    private static function gacelaBulletList(array $items): string
    {
        return implode("\n", array_map(static fn (string $item): string => '  - ' . $item, $items));
    }
}
