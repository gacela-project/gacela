<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\RenamedPillar;

use ArrayIterator;
use Composer\Autoload\ClassLoader;
use Gacela\Console\Domain\AllAppModules\AllAppModulesFinder;
use Gacela\Console\Domain\AllAppModules\AppModuleCreator;
use Gacela\Console\Infrastructure\Command\DebugModuleCommand;
use Gacela\Console\Infrastructure\Command\DebugModulesCommand;
use Gacela\Console\Infrastructure\Command\DoctorCommand;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\ClassResolver\Config\ConfigResolver;
use Gacela\Framework\ClassResolver\Factory\FactoryResolver;
use Gacela\Framework\ClassResolver\Provider\ProviderResolver;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Util\DirectoryUtil;
use IteratorIterator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SplFileInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;
use function basename;
use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;

/**
 * The class of a Factory was renamed and its file was not. Whoever asks for the
 * old name has the file run, and a second run ends the process with "Cannot
 * redeclare class". The loader of this test counts the questions and answers
 * the first one only.
 */
final class RenamedPillarTest extends TestCase
{
    private string $root;

    private ClassLoader $loader;

    /** The name that the configuration still has for an event that was renamed. */
    private string $eventClass = '';

    /** @var array<string, int> how often the loader was asked for each file */
    private array $asked = [];

    protected function setUp(): void
    {
        $namespace = 'RenamedPillar' . bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-renamed-' . bin2hex(random_bytes(4));
        $directory = $this->root . DIRECTORY_SEPARATOR . 'Shop' . DIRECTORY_SEPARATOR;
        mkdir($directory, 0o777, true);
        file_put_contents($directory . 'ShopFacade.php', sprintf('<?php namespace %s\Shop; final class ShopFacade extends \Gacela\Framework\AbstractFacade {}', $namespace));
        file_put_contents($directory . 'ShopFactory.php', sprintf('<?php namespace %s\Shop; final class StoreFactory extends \Gacela\Framework\AbstractFactory {}', $namespace));
        file_put_contents($directory . 'OrderEvent.php', sprintf('<?php namespace %s\Shop; abstract class OrderPlaced implements \Gacela\Framework\Event\GacelaEventInterface {}', $namespace));

        $this->loader = $this->loaderThatAnswersOnce();
        $this->loader->addPsr4($namespace . '\\', $this->root);
        $this->loader->register();

        $this->eventClass = $namespace . '\Shop\OrderEvent';

        $this->bootstrap();
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();
        Gacela::resetCache();
        DirectoryUtil::removeDir($this->root);
    }

    /**
     * @param class-string<Command> $command
     * @param array<string, string> $input
     */
    #[TestWith([DebugModuleCommand::class, ['module' => 'Shop']])]
    #[TestWith([DebugModulesCommand::class, []])]
    public function test_the_file_of_the_factory_runs_once(string $command, array $input): void
    {
        $tester = new CommandTester(new $command());

        self::assertSame(0, $tester->execute($input));
        self::assertStringContainsString('ShopFacade', $tester->getDisplay());
        self::assertSame(1, $this->asked['ShopFactory.php'] ?? 0);
    }

    /**
     * As two tests of one class do, each with its own bootstrap. The order of
     * the files is the one of the disk: with the Facade first, the resolver is
     * the one that runs the file of the Factory.
     *
     * @param list<string> $order
     */
    #[TestWith([['ShopFacade.php', 'ShopFactory.php']])]
    #[TestWith([['ShopFactory.php', 'ShopFacade.php']])]
    public function test_the_next_search_after_a_reset_does_not_run_it_again(array $order): void
    {
        $files = new ArrayIterator(array_map(
            fn (string $name): SplFileInfo => new SplFileInfo($this->root . DIRECTORY_SEPARATOR . 'Shop' . DIRECTORY_SEPARATOR . $name),
            $order,
        ));
        $search = static fn (): array => (new AllAppModulesFinder(
            new IteratorIterator($files),
            new AppModuleCreator(new FactoryResolver(), new ConfigResolver(), new ProviderResolver()),
        ))->findAllAppModules('');

        self::assertCount(1, $search());
        $this->bootstrap();
        self::assertCount(1, $search());

        self::assertSame(1, $this->asked['ShopFactory.php'] ?? 0);
    }

    /**
     * The search for events runs the file, and then a check asks for the name
     * that the configuration has.
     */
    public function test_doctor_names_a_listener_of_an_event_that_was_renamed(): void
    {
        $tester = new CommandTester(new DoctorCommand());

        $tester->execute([]);

        self::assertStringContainsString($this->eventClass, $tester->getDisplay());
        self::assertStringContainsString('names no class or interface', $tester->getDisplay());
        self::assertSame(1, $this->asked['OrderEvent.php'] ?? 0);
    }

    private function bootstrap(): void
    {
        Gacela::bootstrap($this->root, function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false);
            $config->registerSpecificListener($this->eventClass, static function (): void {
            });
        });
    }

    private function loaderThatAnswersOnce(): ClassLoader
    {
        return new class($this->root . DIRECTORY_SEPARATOR . 'vendor', $this->asked) extends ClassLoader {
            /**
             * @param array<string, int> $asked
             */
            public function __construct(string $vendorDir, private array &$asked)
            {
                parent::__construct($vendorDir);
            }

            /**
             * @param string $class
             */
            public function loadClass($class): ?bool
            {
                $file = $this->findFile($class);
                if ($file === false) {
                    return null;
                }

                $name = basename($file);
                $this->asked[$name] = ($this->asked[$name] ?? 0) + 1;

                return $this->asked[$name] === 1 ? parent::loadClass($class) : null;
            }
        };
    }
}
