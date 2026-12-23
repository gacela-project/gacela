<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Application\Doctor\Check;

use Composer\Autoload\ClassLoader;
use Gacela\Console\Application\Doctor\Check\UnresolvedPillarFileCheck;
use Gacela\Console\Application\Doctor\CheckStatus;
use Gacela\Console\Domain\AllAppModules\AppModule;
use GacelaTest\Feature\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;

/**
 * A class that extends the base of a pillar and is not called as one. CI jobs
 * run `doctor --strict`, so what a project may do on purpose has to pass.
 */
final class MisnamedPillarTest extends TestCase
{
    private const FACADE = ['BlogFacade.php' => 'final class BlogFacade extends \Gacela\Framework\AbstractFacade {}'];

    private string $root = '';

    private string $namespace = '';

    private ClassLoader $loader;

    protected function setUp(): void
    {
        $this->namespace = 'Misnamed' . bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-misnamed-' . bin2hex(random_bytes(4));
        $this->loader = new ClassLoader($this->root . DIRECTORY_SEPARATOR . 'vendor');
        $this->loader->addPsr4($this->namespace . '\\', $this->root);
        $this->loader->register();
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();
        DirectoryUtil::removeDir($this->root);
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('mistakes')]
    public function test_a_pillar_that_nobody_looks_for_is_a_warning(array $files, string $file, string $kind): void
    {
        $result = $this->check($files);

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertSame([sprintf(
            '%1$s\Blog — %2$s extends Abstract%3$s under another name -- the resolver looks for `%1$s\Blog\Blog%3$s`',
            $this->namespace,
            $file,
            $kind,
        )], $result->details);
        self::assertStringContainsString('rename the file and its class', $result->remediation);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'the name of 1.x' => [
            ['BlogDependencyProvider.php' => 'final class BlogDependencyProvider extends \Gacela\Framework\AbstractProvider {}'],
            'BlogDependencyProvider.php',
            'Provider',
        ];
        yield 'a typo in the suffix' => [
            ['BlogProvder.php' => 'final class BlogProvder extends \Gacela\Framework\AbstractProvider {}'],
            'BlogProvder.php',
            'Provider',
        ];
        yield 'renamed by an editor, which changes the Facade too' => [
            [
                'BlogFacade.php' => '/** @extends \Gacela\Framework\AbstractFacade<BlogServiceFactory> */ final class BlogFacade extends \Gacela\Framework\AbstractFacade {}',
                'BlogServiceFactory.php' => 'final class BlogServiceFactory extends \Gacela\Framework\AbstractFactory {}',
            ],
            'BlogServiceFactory.php',
            'Factory',
        ];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('choices')]
    public function test_what_a_project_does_on_purpose_passes(array $files): void
    {
        self::assertSame(CheckStatus::Ok, $this->check($files)->status);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function choices(): iterable
    {
        yield 'a base of the same name from another library' => [[
            'AbstractProvider.php' => 'abstract class AbstractProvider {}',
            'GithubProvider.php' => 'final class GithubProvider extends AbstractProvider {}',
        ]];
        yield 'a base for the modules of the project' => [[
            'AbstractModuleConfig.php' => 'abstract class AbstractModuleConfig extends \Gacela\Framework\AbstractConfig {}',
        ]];
        yield 'a Factory that a command names' => [[
            'BlogAdminFactory.php' => 'final class BlogAdminFactory extends \Gacela\Framework\AbstractFactory {}',
            'Command/AdminCommand.php' => '#[\Gacela\Framework\ServiceResolver\ServiceMap(method: "getFactory", className: \Misnamed\Blog\BlogAdminFactory::class)] final class AdminCommand {}',
        ]];
        yield 'a class that cannot be loaded' => [[
            'GithubProvider.php' => 'final class Token {} final class GithubProvider extends \NotInstalled\AbstractProvider {}',
        ]];
        yield 'the pillar beside a second one' => [[
            'BlogFactory.php' => 'final class BlogFactory extends \Gacela\Framework\AbstractFactory {}',
            'BlogTestFactory.php' => 'final class BlogTestFactory extends \Gacela\Framework\AbstractFactory {}',
        ]];
    }

    /**
     * @param array<string, string> $files
     */
    private function check(array $files): \Gacela\Console\Application\Doctor\CheckResult
    {
        foreach ($files + self::FACADE as $name => $code) {
            $path = $this->root . DIRECTORY_SEPARATOR . 'Blog' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o777, true);
            }

            file_put_contents($path, sprintf('<?php namespace %s\Blog; %s', $this->namespace, $code));
        }

        $factory = $this->namespace . '\Blog\BlogFactory';
        $module = new AppModule(
            $this->namespace . '\Blog',
            'Blog',
            $this->namespace . '\Blog\BlogFacade',
            isset($files['BlogFactory.php']) ? $factory : null,
        );

        return (new UnresolvedPillarFileCheck([$module]))->run();
    }
}
