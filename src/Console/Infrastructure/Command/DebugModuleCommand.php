<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\Application\Debug\DependencyTreeInspector;
use Gacela\Console\Application\Debug\DependencyTreeRenderer;
use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\PublicApi\ModulePublicApiScanner;
use Gacela\Framework\Attribute\ProvidesScanner;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_values;
use function class_exists;
use function json_encode;
use function ltrim;

use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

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
            ->setDescription('Inspect a module: resolved gacela classes, container bindings, and dependency tree')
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
                ? json_encode(['error' => $message], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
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
                'facade' => $module->facadeClass(),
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

        $output->writeln(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        return Command::SUCCESS;
    }

    private function renderModule(OutputInterface $output, AppModule $module, bool $treeOnly): void
    {
        // The Facade below names the module in full, but not with the tree alone.
        $output->writeln(sprintf('<info>Module: %s</info>', $treeOnly ? $module->fullModuleName() : $module->moduleName()));

        if (!$treeOnly) {
            $this->renderResolvedClasses($output, $module);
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

    /**
     * The ids this module's own Provider declares, which is the question
     * `getProvidedDependency('...')` asks and the one nothing here answered:
     * the Provider was listed as a pillar and its whole purpose left blank,
     * while `Bindings` below reports the *application's* container, identical
     * for every module printed.
     *
     * Attribute-declared ids only, and labelled as such. A Provider may also
     * `set()` ids imperatively inside `provideModuleDependencies()`, and
     * finding those means running it against a container -- which resolves the
     * services, for a command whose job is to describe rather than to build.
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
     * The classes this module lets other modules touch without going through
     * its Facade -- the ones carrying `#[PublicApi]`, and the ones sitting in a
     * sub-namespace it publishes by convention.
     *
     * The surface is declared where each class lives, which is the right place
     * to write it and the wrong place to read it from: answering "what does
     * Billing export" used to mean opening every file in Billing. The same
     * boundary the analysers use decides, so this section and what PHPStan and
     * Psalm let through cannot disagree.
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
     * The application's container, which is why this takes no module: bindings
     * are registered on one container for the whole project, so there is no
     * module-scoped answer to give here.
     *
     * It used to say `Bindings` under a heading naming the module, next to four
     * sections that really are about that module -- so an id another module's
     * Provider declares read as this one depending on it, and an id missing
     * from the list read as this one not binding it. `Provides` above is the
     * module-scoped section; this one is labelled for what it is.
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
