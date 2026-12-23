<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\BrokenFacade;

use Composer\Autoload\ClassLoader;
use Gacela\Console\Infrastructure\Command\CacheWarmCommand;
use Gacela\Console\Infrastructure\Command\DebugGraphCommand;
use Gacela\Console\Infrastructure\Command\DebugModulesCommand;
use Gacela\Console\Infrastructure\Command\DoctorCommand;
use Gacela\Console\Infrastructure\Command\ListModulesCommand;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;

/**
 * The only Facade of a project does not load. Its module is in no list, and the
 * commands said "no modules found", or nothing.
 */
final class BrokenFacadeTest extends TestCase
{
    private const SYNTAX_ERROR = 'final class ShopFacade extends \\Gacela\\Framework\\AbstractFacade { public function x( {} }';

    /** The search for modules does not load this one: nothing in it extends a class. */
    private const ERROR_IN_THE_HEADER = 'final class ShopFacade extend AbstractFacade {}';

    private const MISSING_PARENT = 'final class ShopFacade extends \\NotInstalled\\BaseFacade {}';

    private string $root = '';

    private string $namespace = '';

    private ClassLoader $loader;

    protected function setUp(): void
    {
        $this->namespace = 'BrokenFacade' . bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-broken-facade-' . bin2hex(random_bytes(4));
        mkdir($this->root . DIRECTORY_SEPARATOR . 'Shop', 0o777, true);

        $this->loader = new ClassLoader($this->root . DIRECTORY_SEPARATOR . 'vendor');
        $this->loader->addPsr4($this->namespace . '\\', $this->root);
        $this->loader->register();

        Gacela::bootstrap($this->root, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false);
        });
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();
        Gacela::resetCache();
        DirectoryUtil::removeDir($this->root);
    }

    /**
     * @param class-string<Command> $command
     */
    #[TestWith([ListModulesCommand::class, self::SYNTAX_ERROR, 'syntax error', Command::SUCCESS])]
    #[TestWith([DebugModulesCommand::class, self::SYNTAX_ERROR, 'syntax error', Command::SUCCESS])]
    #[TestWith([DebugGraphCommand::class, self::SYNTAX_ERROR, 'syntax error', Command::SUCCESS])]
    #[TestWith([ListModulesCommand::class, self::MISSING_PARENT, 'NotInstalled\\BaseFacade', Command::SUCCESS])]
    #[TestWith([CacheWarmCommand::class, self::SYNTAX_ERROR, 'syntax error', Command::FAILURE])]
    #[TestWith([CacheWarmCommand::class, self::ERROR_IN_THE_HEADER, 'syntax error', Command::FAILURE])]
    #[TestWith([CacheWarmCommand::class, self::MISSING_PARENT, 'NotInstalled\\BaseFacade', Command::SUCCESS])]
    #[TestWith([DoctorCommand::class, self::SYNTAX_ERROR, 'syntax error', Command::FAILURE])]
    public function test_the_command_names_the_facade_and_the_place(string $command, string $code, string $reason, int $exitCode): void
    {
        $path = $this->writeFacade('Shop', $code);

        $tester = new CommandTester(new $command());

        self::assertSame($exitCode, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString(sprintf('%s\\Shop\\ShopFacade — php cannot load this class: ', $this->namespace), $tester->getDisplay());
        self::assertStringContainsString($reason, $tester->getDisplay());
        self::assertStringContainsString($path . ':3', $tester->getDisplay());
    }

    /**
     * A test may keep one on purpose, and the default scan finds it.
     */
    #[TestWith(['Tests', null])]
    #[TestWith(['Linter', '{"autoload-dev": {"psr-4": {"%s\\\\Linter\\\\": "Linter/"}}}'], 'a namespace of autoload-dev')]
    public function test_a_broken_facade_among_the_tests_fails_nothing(string $directory, ?string $composerJson): void
    {
        if ($composerJson !== null) {
            file_put_contents($this->root . DIRECTORY_SEPARATOR . 'composer.json', sprintf($composerJson, $this->namespace));
        }

        mkdir($this->root . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . 'Shop', 0o777, true);
        $this->writeFacade($directory . '\\Shop', self::SYNTAX_ERROR);

        $warm = new CommandTester(new CacheWarmCommand());
        $doctor = new CommandTester(new DoctorCommand());

        self::assertSame(Command::SUCCESS, $warm->execute([]));
        self::assertStringNotContainsString('Not warmed', $warm->getDisplay());
        self::assertSame(Command::SUCCESS, $doctor->execute([]));
        self::assertStringContainsString('syntax error', $doctor->getDisplay());
    }

    /**
     * Tests in the namespace of the code are common, and the code still counts.
     */
    public function test_a_namespace_that_tests_share_is_not_a_test(): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . 'composer.json', sprintf(
            '{"autoload": {"psr-4": {"%1$s\\\\": "src/"}}, "autoload-dev": {"psr-4": {"%1$s\\\\": "tests/"}}}',
            $this->namespace,
        ));
        $this->writeFacade('Shop', self::SYNTAX_ERROR);

        self::assertSame(Command::FAILURE, (new CommandTester(new CacheWarmCommand()))->execute([]));
    }

    /**
     * The file holds a class more, so it cannot run again: what is known of the
     * first run has to do, also in the next command.
     */
    public function test_a_syntax_error_in_an_interface_of_the_facade_fails_every_time(): void
    {
        $this->writeFacade('Shop', 'final class Result {} final class ShopFacade extends \\Gacela\\Framework\\AbstractFacade implements ShopFacadeInterface {}');
        file_put_contents(
            $this->root . DIRECTORY_SEPARATOR . 'Shop' . DIRECTORY_SEPARATOR . 'ShopFacadeInterface.php',
            sprintf('<?php namespace %s\\Shop; interface ShopFacadeInterface { public function run( : int; }', $this->namespace),
        );

        self::assertSame(Command::FAILURE, (new CommandTester(new CacheWarmCommand()))->execute([]));
        self::assertSame(Command::FAILURE, (new CommandTester(new CacheWarmCommand()))->execute([]));
        self::assertSame(Command::FAILURE, (new CommandTester(new DoctorCommand()))->execute([]));
    }

    private function writeFacade(string $module, string $code): string
    {
        $path = $this->root . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $module) . DIRECTORY_SEPARATOR . 'ShopFacade.php';
        file_put_contents($path, sprintf("<?php\nnamespace %s\\%s;\n%s", $this->namespace, $module, $code));

        return (string) realpath($path);
    }
}
