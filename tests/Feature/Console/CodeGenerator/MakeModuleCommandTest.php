<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\CodeGenerator;

use Gacela\Console\Infrastructure\Command\MakeModuleCommand;
use Gacela\Console\Infrastructure\ConsoleBootstrap;
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

use function sprintf;

final class MakeModuleCommandTest extends TestCase
{
    private const CACHE_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'TestModule';

    public static function tearDownAfterClass(): void
    {
        DirectoryUtil::removeDir(self::CACHE_DIR);
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ServiceModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ProvidesModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'MinimalModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'MinimalTemplateModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'MinimalRunModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'PreviewModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ExistingModule');
        DirectoryUtil::removeDir(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ReplaceModule');
    }

    protected function setUp(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
        });
        DirectoryUtil::removeDir(self::CACHE_DIR);
    }

    public function test_make_module_command_description(): void
    {
        $bootstrap = new ConsoleBootstrap();
        $command = $bootstrap->find('make:module');

        $description = $command->getDescription();

        self::assertStringContainsString('Generate a basic module with an empty ', $description);
        self::assertStringContainsString('Facade', $description);
        self::assertStringContainsString('Factory', $description);
        self::assertStringContainsString('Config', $description);
        self::assertStringContainsString('Provider', $description);

        self::assertStringStartsWith('Generate a basic module with an empty ', $description);
    }

    #[DataProvider('createModulesProvider')]
    public function test_make_module(string $fileName, bool $shortName): void
    {
        $shortNameFlag = $shortName ? '--short-name' : '';
        $input = new StringInput('make:module Psr4CodeGeneratorData/TestModule ' . $shortNameFlag);
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);
        $bootstrap->run($input, $output);

        $expectedOutput = <<<OUT
> Path 'data/TestModule/{$fileName}Facade.php' created successfully
> Path 'data/TestModule/{$fileName}Factory.php' created successfully
> Path 'data/TestModule/{$fileName}Config.php' created successfully
> Path 'data/TestModule/{$fileName}Provider.php' created successfully
Module 'TestModule' created successfully
Composer cannot load Psr4CodeGeneratorData\TestModule\\{$fileName}Facade yet. Run: composer dump-autoload
OUT;

        if (strcasecmp(substr(PHP_OS, 0, 3), 'WIN') === 0) {
            $expectedOutput = str_replace("\n", PHP_EOL, $expectedOutput);
        }

        self::assertSame($expectedOutput, trim($output->fetch()));

        self::assertFileExists(sprintf('%s/data/TestModule/%sFacade.php', __DIR__, $fileName));
        self::assertFileExists(sprintf('%s/data/TestModule/%sFactory.php', __DIR__, $fileName));
        self::assertFileExists(sprintf('%s/data/TestModule/%sConfig.php', __DIR__, $fileName));
        self::assertFileExists(sprintf('%s/data/TestModule/%sProvider.php', __DIR__, $fileName));
    }

    public function test_a_fully_qualified_path_creates_the_module_pillars(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());

        $exit = $tester->execute(['path' => '\\Psr4CodeGeneratorData\\TestModule']);

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        foreach (['Facade', 'Factory', 'Config', 'Provider'] as $pillar) {
            self::assertFileExists(self::CACHE_DIR . DIRECTORY_SEPARATOR . 'TestModule' . $pillar . '.php');
        }
    }

    public static function createModulesProvider(): iterable
    {
        yield 'module' => ['TestModule', false];
        yield 'module -s' => ['', true];
    }

    /**
     * The module sits at the psr-4 root, whose directory (`data`) is not its
     * name: the summary names the module its classes are prefixed with.
     */
    public function test_a_root_level_module_is_named_after_its_namespace(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());

        try {
            $tester->execute(['path' => 'Psr4CodeGeneratorData']);

            self::assertStringContainsString("Module 'Psr4CodeGeneratorData' created successfully", $tester->getDisplay());
        } finally {
            foreach (['Facade', 'Factory', 'Config', 'Provider'] as $pillar) {
                @unlink(__DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'Psr4CodeGeneratorData' . $pillar . '.php');
            }
        }
    }

    /**
     * Scaffolding writes into somebody's project, and `--force` replaces what
     * is there. `dto:generate` could already answer "what would this do?" and
     * the commands that write whole modules could not.
     */
    public function test_a_dry_run_writes_nothing(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());
        $exitCode = $tester->execute(['path' => 'Psr4CodeGeneratorData/DryRunModule', '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertDirectoryDoesNotExist(__DIR__ . '/data/DryRunModule');
    }

    public function test_a_dry_run_names_every_file_and_says_it_wrote_none(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());
        $tester->execute(['path' => 'Psr4CodeGeneratorData/DryRunModule', '--dry-run' => true]);

        $display = $tester->getDisplay();

        foreach (['Facade', 'Factory', 'Config', 'Provider'] as $pillar) {
            self::assertStringContainsString(
                sprintf("Would create 'data/DryRunModule/DryRunModule%s.php'", $pillar),
                $display,
            );
        }

        self::assertStringContainsString('Dry run: nothing was written (4 files).', $display);
    }

    public function test_a_backslash_separated_path_previews_the_same_files_as_the_slash_form(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());
        $exitCode = $tester->execute(['path' => 'Psr4CodeGeneratorData\\DryRunModule', '--dry-run' => true]);

        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        foreach (['Facade', 'Factory', 'Config', 'Provider'] as $pillar) {
            self::assertStringContainsString(
                sprintf("Would create 'data/DryRunModule/DryRunModule%s.php'", $pillar),
                $display,
            );
        }
    }

    /**
     * The property that makes a preview worth reading: it names the paths the
     * real run writes. Asserting the preview alone would pass for a preview
     * that invented them.
     */
    public function test_the_dry_run_names_the_paths_the_real_run_writes(): void
    {
        $preview = new CommandTester(new MakeModuleCommand());
        $preview->execute(['path' => 'Psr4CodeGeneratorData/PreviewModule', '--dry-run' => true]);

        $real = new CommandTester(new MakeModuleCommand());
        $real->execute(['path' => 'Psr4CodeGeneratorData/PreviewModule']);

        self::assertSame(
            $this->pathsIn($preview->getDisplay()),
            $this->pathsIn($real->getDisplay()),
        );
    }

    /**
     * A preview only predicts the real run if it refuses where the real run
     * refuses -- otherwise it reports four files a real run would never write.
     */
    public function test_a_dry_run_refuses_over_an_existing_module_just_as_a_real_run_does(): void
    {
        $first = new CommandTester(new MakeModuleCommand());
        $first->execute(['path' => 'Psr4CodeGeneratorData/ExistingModule']);

        $tester = new CommandTester(new MakeModuleCommand());
        $exitCode = $tester->execute(['path' => 'Psr4CodeGeneratorData/ExistingModule', '--dry-run' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('already exist', $tester->getDisplay());
        self::assertStringNotContainsString('Would create', $tester->getDisplay());
    }

    /**
     * "would replace" is not "would create". One of them loses whatever is in
     * the file, and that is the case somebody runs a preview to check.
     */
    public function test_a_forced_dry_run_says_it_would_replace_rather_than_create(): void
    {
        $first = new CommandTester(new MakeModuleCommand());
        $first->execute(['path' => 'Psr4CodeGeneratorData/ReplaceModule']);

        $tester = new CommandTester(new MakeModuleCommand());
        $exitCode = $tester->execute([
            'path' => 'Psr4CodeGeneratorData/ReplaceModule',
            '--dry-run' => true,
            '--force' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString("Would replace 'data/ReplaceModule/ReplaceModuleFacade.php'", $tester->getDisplay());
        self::assertStringNotContainsString('Would create', $tester->getDisplay());
    }

    /**
     * Only the service template scaffolds a facade test. Accepting the flag on
     * the others wrote four files, reported "created successfully" and produced
     * no test -- so a reader who asked for one believes they have it.
     */
    public function test_with_tests_on_a_template_that_scaffolds_none_is_refused(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());
        $exitCode = $tester->execute(['path' => 'Psr4CodeGeneratorData/NotGenerated', '--with-tests' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('--with-tests only applies to the service template', $tester->getDisplay());
        self::assertStringContainsString('--template=service', $tester->getDisplay());
        self::assertDirectoryDoesNotExist(__DIR__ . '/data/NotGenerated');
    }

    /**
     * `--minimal` is shorthand for a template, so the refusal names the
     * template it resolved to rather than the flag that chose it.
     */
    public function test_the_refusal_names_the_template_the_shorthand_resolved_to(): void
    {
        $tester = new CommandTester(new MakeModuleCommand());
        $tester->execute([
            'path' => 'Psr4CodeGeneratorData/NotGeneratedEither',
            '--with-tests' => true,
            '--minimal' => true,
        ]);

        self::assertStringContainsString('the "minimal" template scaffolds no test', $tester->getDisplay());
    }

    public function test_make_module_with_service_template_generates_a_working_module(): void
    {
        $input = new StringInput('make:module Psr4CodeGeneratorData/ServiceModule --template=service --with-tests');
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);
        $bootstrap->run($input, $output);

        $display = $output->fetch();
        self::assertStringContainsString("Module 'ServiceModule' created successfully", $display);

        // Paths are built at runtime: the files only exist after the command ran.
        $moduleDir = __DIR__ . '/data/ServiceModule';
        $files = [
            $moduleDir . '/ServiceModuleFacade.php',
            $moduleDir . '/ServiceModuleFactory.php',
            $moduleDir . '/ServiceModuleConfig.php',
            $moduleDir . '/ServiceModuleProvider.php',
            $moduleDir . '/Domain/ServiceModuleService.php',
            $moduleDir . '/Tests/ServiceModuleFacadeTest.php',
        ];
        foreach ($files as $file) {
            self::assertFileExists($file);
            // Every generated file must be valid PHP.
            exec(sprintf('php -l %s 2>&1', escapeshellarg($file)), $lintOutput, $lintExit);
            self::assertSame(0, $lintExit, implode("\n", $lintOutput));
        }

        // The generated module actually runs: the facade delegates through
        // the factory to the Domain service. The Psr4CodeGeneratorData
        // namespace is only mapped in the fixture composer.json, so load
        // the generated files explicitly.
        foreach ($files as $file) {
            if (!str_contains($file, '/Tests/')) {
                require_once $file;
            }
        }

        $facadeClass = 'Psr4CodeGeneratorData\ServiceModule\ServiceModuleFacade';
        self::assertTrue(class_exists($facadeClass));

        $execute = [new $facadeClass(), 'execute'];
        self::assertIsCallable($execute);
        self::assertSame('Hello from ServiceModuleService!', $execute());
    }

    public function test_make_module_provider_demonstrates_provides_attribute(): void
    {
        $input = new StringInput('make:module Psr4CodeGeneratorData/ProvidesModule');
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);
        $bootstrap->run($input, $output);

        $providerFile = __DIR__ . '/data/ProvidesModule/ProvidesModuleProvider.php';
        self::assertFileExists($providerFile);

        $contents = (string)file_get_contents($providerFile);

        // Attribute-first: the scaffolded provider demonstrates a typed #[Provides]
        // method as the primary registration path.
        self::assertStringContainsString('use Gacela\Framework\Attribute\Provides;', $contents);
        self::assertStringContainsString('#[Provides(', $contents);
        self::assertStringContainsString('public function clock(): DateTimeImmutable', $contents);

        // ...while keeping the imperative provideModuleDependencies() available (no BC break).
        self::assertStringContainsString(
            "#[Override]\n    public function provideModuleDependencies(Container \$container): void",
            str_replace("\r\n", "\n", $contents),
        );
        self::assertStringContainsString('$this->getProvidedDependency(ProvidesModuleProvider::CLOCK)', $contents);

        // The generated provider must be valid PHP.
        exec(sprintf('php -l %s 2>&1', escapeshellarg($providerFile)), $lintOutput, $lintExit);
        self::assertSame(0, $lintExit, implode("\n", $lintOutput));
    }

    public function test_make_module_minimal_generates_only_facade_and_factory(): void
    {
        $input = new StringInput('make:module Psr4CodeGeneratorData/MinimalModule --minimal');
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);
        $bootstrap->run($input, $output);

        $expectedOutput = <<<OUT
> Path 'data/MinimalModule/MinimalModuleFacade.php' created successfully
> Path 'data/MinimalModule/MinimalModuleFactory.php' created successfully
Module 'MinimalModule' created successfully
Composer cannot load Psr4CodeGeneratorData\MinimalModule\MinimalModuleFacade yet. Run: composer dump-autoload
OUT;

        if (strcasecmp(substr(PHP_OS, 0, 3), 'WIN') === 0) {
            $expectedOutput = str_replace("\n", PHP_EOL, $expectedOutput);
        }

        self::assertSame($expectedOutput, trim($output->fetch()));

        $moduleDir = __DIR__ . '/data/MinimalModule';
        self::assertFileExists($moduleDir . '/MinimalModuleFacade.php');
        self::assertFileExists($moduleDir . '/MinimalModuleFactory.php');

        // Config and Provider are optional pillars: the minimal template omits them.
        self::assertFileDoesNotExist($moduleDir . '/MinimalModuleConfig.php');
        self::assertFileDoesNotExist($moduleDir . '/MinimalModuleProvider.php');
    }

    public function test_make_module_template_minimal_is_equivalent_to_the_flag(): void
    {
        $input = new StringInput('make:module Psr4CodeGeneratorData/MinimalTemplateModule --template=minimal');
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);

        $exitCode = $bootstrap->run($input, $output);

        self::assertSame(0, $exitCode);

        $moduleDir = __DIR__ . '/data/MinimalTemplateModule';
        self::assertFileExists($moduleDir . '/MinimalTemplateModuleFacade.php');
        self::assertFileExists($moduleDir . '/MinimalTemplateModuleFactory.php');
        self::assertFileDoesNotExist($moduleDir . '/MinimalTemplateModuleConfig.php');
        self::assertFileDoesNotExist($moduleDir . '/MinimalTemplateModuleProvider.php');
    }

    public function test_make_module_minimal_module_resolves_and_runs_without_config_or_provider(): void
    {
        $input = new StringInput('make:module Psr4CodeGeneratorData/MinimalRunModule --minimal');
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);
        $bootstrap->run($input, $output);

        $moduleDir = __DIR__ . '/data/MinimalRunModule';
        $facadeFile = $moduleDir . '/MinimalRunModuleFacade.php';
        $factoryFile = $moduleDir . '/MinimalRunModuleFactory.php';

        // Only the two pillars exist; no Config/Provider on disk.
        self::assertFileExists($facadeFile);
        self::assertFileExists($factoryFile);
        self::assertFileDoesNotExist($moduleDir . '/MinimalRunModuleConfig.php');
        self::assertFileDoesNotExist($moduleDir . '/MinimalRunModuleProvider.php');

        // Every generated file must be valid PHP.
        foreach ([$facadeFile, $factoryFile] as $file) {
            exec(sprintf('php -l %s 2>&1', escapeshellarg($file)), $lintOutput, $lintExit);
            self::assertSame(0, $lintExit, implode("\n", $lintOutput));
        }

        // The Psr4CodeGeneratorData namespace is only mapped in the fixture
        // composer.json, so load the generated files explicitly.
        require_once $facadeFile;
        require_once $factoryFile;

        $facadeClass = 'Psr4CodeGeneratorData\MinimalRunModule\MinimalRunModuleFacade';
        $factoryClass = 'Psr4CodeGeneratorData\MinimalRunModule\MinimalRunModuleFactory';
        self::assertTrue(class_exists($facadeClass));

        // The module resolves and runs: the Facade resolves its own generated
        // Factory through the framework with no Config or Provider present (no
        // exception thrown, and not the anonymous fallback factory).
        $factory = (new $facadeClass())->getFactory();
        self::assertInstanceOf(AbstractFactory::class, $factory);
        self::assertSame($factory::class, $factoryClass);
    }

    public function test_make_module_with_unknown_template_fails(): void
    {
        $input = new StringInput('make:module Psr4CodeGeneratorData/AnotherModule --template=nope');
        $output = new BufferedOutput();

        $bootstrap = new ConsoleBootstrap();
        $bootstrap->setAutoExit(false);

        $exitCode = $bootstrap->run($input, $output);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unknown template "nope"', $output->fetch());
    }

    /**
     * The quoted path of every reported line, whichever verb reported it.
     *
     * @return list<string>
     */
    private function pathsIn(string $display): array
    {
        preg_match_all("/'([^']+\.php)'/", $display, $matches);

        return $matches[1];
    }
}
