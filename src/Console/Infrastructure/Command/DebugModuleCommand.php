<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\Application\Debug\DependencyTreeInspector;
use Gacela\Console\Application\Debug\DependencyTreeRenderer;
use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\PublicApi\FacadeMethods;
use Gacela\Console\Domain\PublicApi\ModulePublicApiScanner;
use Gacela\Framework\Attribute\ProvidesScanner;
use Gacela\Framework\Gacela;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_values;
use function class_exists;
use function dirname;
use function ltrim;
use function realpath;
use function rtrim;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @method ConsoleFacade getFacade()
 */
#[ServiceMap(method: 'getFacade', className: ConsoleFacade::class)]
final class DebugModuleCommand extends Command
{
    use ServiceResolverAwareTrait;

    private const NOT_FOUND = '(not found)';

    protected function configure(): void
    {
        $this->setName('debug:module')
            ->setDescription('Inspect a module: directory, resolved classes, Facade methods, container bindings, and dependency tree')
            ->addArgument('module', InputArgument::REQUIRED, 'Module name, or a part of it to see every match', null, fn (): array => ModuleCompletion::names($this->getFacade()->findAllAppModules()))
            ->addOption('json', 'j', InputOption::VALUE_NONE, 'Output machine-readable JSON')
            ->addOption('tree', 't', InputOption::VALUE_NONE, 'Only print the dependency tree');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $moduleName = ltrim(ConsoleInput::argument($input, 'module'), '\\/');
        $modules = $this->getFacade()->findAllAppModules($moduleName);

        if ($modules === []) {
            $message = sprintf('No module matches "%s".', $moduleName);
            $output->writeln($input->getOption('json') === true
                ? ConsoleJson::encode(['error' => $message])
                : sprintf('<comment>%s</comment>', $message));

            if ($input->getOption('json') !== true) {
                $this->suggestModules($output, $moduleName);
            }

            return Command::FAILURE;
        }

        $named = array_filter($modules, static fn (AppModule $module): bool => $module->isNamed($moduleName));
        if ($named !== []) {
            $modules = array_values($named);
        }

        if ($input->getOption('json') === true) {
            return $this->renderJson($output, $modules);
        }

        $treeOnly = $input->getOption('tree') === true;
        foreach ($modules as $module) {
            $this->renderModule($output, $module, $treeOnly);
        }

        return Command::SUCCESS;
    }

    private function suggestModules(OutputInterface $output, string $moduleName): void
    {
        $suggestions = ModuleSuggestions::for($moduleName, $this->getFacade()->findAllAppModules());

        if ($suggestions !== '') {
            $output->writeln($suggestions);
        }
    }

    /**
     * @param list<AppModule> $modules
     */
    private function renderJson(OutputInterface $output, array $modules): int
    {
        $bindings = $this->getFacade()->getContainerBindings();
        $contextualBindings = $this->getFacade()->getContainerContextualBindings();

        $payload = [];
        foreach ($modules as $module) {
            $payload[] = [
                'module' => $module->moduleName(),
                'fullModuleName' => $module->fullModuleName(),
                'path' => $this->pathOf($module),
                'facade' => $module->facadeClass(),
                'facadeMethods' => FacadeMethods::signaturesOf($module->facadeClass()),
                'factory' => $module->factoryClass(),
                'config' => $module->configClass(),
                'provider' => $module->providerClass(),
                'provides' => $this->providedIds($module),
                'publicApi' => $this->publicApi($module),
                'bindings' => $bindings,
                'contextualBindings' => $contextualBindings,
                'dependencyTree' => $this->getFacade()->getContainerDependencyTree($module->facadeClass()),
            ];
        }

        $output->writeln(ConsoleJson::encode($payload));

        return Command::SUCCESS;
    }

    private function renderModule(OutputInterface $output, AppModule $module, bool $treeOnly): void
    {
        // The Facade below names the module in full, but not with the tree alone.
        $output->writeln(sprintf('<info>Module: %s</info>', $treeOnly ? $module->fullModuleName() : $module->moduleName()));

        if (!$treeOnly) {
            $output->writeln(sprintf('  <fg=cyan>Path</>      → %s', $this->pathOf($module)));
            $this->renderResolvedClasses($output, $module);
            $this->renderFacadeMethods($output, $module);
            $this->renderProvides($output, $module);
            $this->renderPublicApi($output, $module);
            $this->renderBindings($output);
        }

        $this->renderDependencyTree($output, $module);
        $output->writeln('');
    }

    private function renderResolvedClasses(OutputInterface $output, AppModule $module): void
    {
        $output->writeln(sprintf('  <fg=cyan>Facade</>    → %s', $module->facadeClass()));
        $output->writeln(sprintf('  <fg=cyan>Factory</>   → %s', $module->factoryClass() ?? self::NOT_FOUND));
        $output->writeln(sprintf('  <fg=cyan>Config</>    → %s', $module->configClass() ?? self::NOT_FOUND));
        $output->writeln(sprintf('  <fg=cyan>Provider</>  → %s', $module->providerClass() ?? self::NOT_FOUND));
    }

    private function renderFacadeMethods(OutputInterface $output, AppModule $module): void
    {
        $output->writeln('  <fg=cyan>Facade methods</>:');

        $signatures = FacadeMethods::signaturesOf($module->facadeClass());
        if ($signatures === []) {
            $output->writeln('    (none)');

            return;
        }

        foreach ($signatures as $signature) {
            $output->writeln('    ' . OutputFormatter::escape($signature));
        }
    }

    /**
     * Relative to the application root, with forward slashes on every platform.
     * A module outside the root, such as one of a linked package, keeps its full path.
     */
    private function pathOf(AppModule $module): string
    {
        $directory = $this->normalized(dirname((string) (new ReflectionClass($module->facadeClass()))->getFileName()));
        $root = $this->normalized(Gacela::rootDir()) . '/';

        return str_starts_with($directory, $root) ? substr($directory, strlen($root)) : $directory;
    }

    private function normalized(string $path): string
    {
        return rtrim(str_replace('\\', '/', realpath($path) ?: $path), '/');
    }

    /**
     * The ids this module's own Provider declares by attribute, and labelled as such.
     * Finding the ones it `set()`s in `provideModuleDependencies()` would mean
     * running it, and this command does not build services.
     */
    private function renderProvides(OutputInterface $output, AppModule $module): void
    {
        $output->writeln('  <fg=cyan>Provides</> (#[Provides]):');

        $ids = $this->providedIds($module);
        if ($ids === []) {
            $output->writeln('    (none)');

            return;
        }

        foreach ($ids as $id) {
            $output->writeln(sprintf('    %s', $id));
        }
    }

    /**
     * @return list<string>
     */
    private function providedIds(AppModule $module): array
    {
        $providerClass = $module->providerClass();
        if ($providerClass === null || !class_exists($providerClass)) {
            return [];
        }

        $ids = [];
        foreach (ProvidesScanner::entriesFor(new ReflectionClass($providerClass)) as $entry) {
            $ids[] = $entry['id'];
        }

        sort($ids);

        return $ids;
    }

    /**
     * The classes other modules may use without going through the Facade: those with
     * `#[PublicApi]`, and those in a sub-namespace the module publishes by convention.
     */
    private function renderPublicApi(OutputInterface $output, AppModule $module): void
    {
        $output->writeln('  <fg=cyan>Public API</> (#[PublicApi] + namespace convention):');

        $published = $this->publicApi($module);
        if ($published === []) {
            $output->writeln('    (none)');

            return;
        }

        foreach ($published as $class) {
            $output->writeln(sprintf('    %s', $class));
        }
    }

    /**
     * @return list<string>
     */
    private function publicApi(AppModule $module): array
    {
        return (new ModulePublicApiScanner())->scan($module);
    }

    /**
     * The bindings of the application's container, which are the same for every module.
     * `Provides` above is the module's own section.
     */
    private function renderBindings(OutputInterface $output): void
    {
        $bindings = $this->getFacade()->getContainerBindings();
        $contextualBindings = $this->getFacade()->getContainerContextualBindings();

        $output->writeln('  <fg=cyan>Application bindings</> (project-wide):');

        if ($bindings === [] && $contextualBindings === []) {
            $output->writeln('    (none)');

            return;
        }

        foreach ($bindings as $abstract => $concrete) {
            $output->writeln(sprintf('    %s => %s', $abstract, $concrete));
        }

        foreach ($contextualBindings as $consumer => $needs) {
            foreach ($needs as $abstract => $concrete) {
                $output->writeln(sprintf('    %s (contextual for %s) => %s', $abstract, $consumer, $concrete));
            }
        }
    }

    private function renderDependencyTree(OutputInterface $output, AppModule $module): void
    {
        $output->writeln('  <fg=cyan>Dependency tree</> (Facade):');

        $inspection = (new DependencyTreeInspector())->inspect($module->facadeClass());

        if ($inspection->tree === []) {
            $output->writeln('    (no dependencies)');

            return;
        }

        foreach ((new DependencyTreeRenderer())->render($inspection->tree, '    ') as $line) {
            $output->writeln($line);
        }
    }
}
