<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Exception;

use Closure;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Exception\ErrorSuggestionHelper;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Framework\MissingFile\MissingContainerServiceKey\Facade as MissingServiceFacade;
use GacelaTest\Feature\Framework\PluginStacks\Checkout\CheckoutFacade;
use GacelaTest\Feature\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function bin2hex;
use function chdir;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function getcwd;
use function implode;
use function mkdir;
use function random_bytes;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function sys_get_temp_dir;
use function var_export;

use const E_USER_DEPRECATED;
use const PATH_SEPARATOR;
use const PHP_BINARY;

/**
 * Gacela accepts any directory as the root. From `public/`, or from `__DIR__` in
 * a test, everything that gacela.php declares is missing, and the messages sent
 * the reader into a file that is right.
 */
final class WrongRootTest extends TestCase
{
    private string $project;

    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = (string) getcwd();
        $this->project = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-wrong-root-' . bin2hex(random_bytes(4));
        mkdir($this->project . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'public', 0o777, true);
        file_put_contents($this->project . DIRECTORY_SEPARATOR . 'gacela.php', '<?php return static function (): void {};');
        Gacela::resetCache();
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        Gacela::resetCache();
        DirectoryUtil::removeDir($this->project);
    }

    /**
     * @param Closure(string):string $rootOf
     */
    #[DataProvider('roots')]
    public function test_the_messages_name_the_root_and_the_nearest_file(Closure $rootOf): void
    {
        $root = $rootOf($this->project);
        Gacela::bootstrap($root);
        $expected = sprintf(
            'The root directory given to Gacela::bootstrap() is "%s", which has no gacela.php. The nearest one is in "%s".',
            $root,
            (string) realpath($this->project),
        );

        self::assertStringContainsString($expected, $this->messageOf(static fn (): mixed => Config::getInstance()->get('customer_file')));
        self::assertStringContainsString($expected, $this->messageOf((new CheckoutFacade())->priceOf(...), [100]));
        self::assertStringContainsString($expected, $this->messageOf((new MissingServiceFacade())->domainService(...)));
    }

    /**
     * @return iterable<string, array{Closure(string):string}>
     */
    public static function roots(): iterable
    {
        yield 'below the project' => [static fn (string $project): string => $project . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'public'];
        yield 'relative to it' => [static function (string $project): string {
            chdir($project);

            return 'web';
        }];
    }

    public function test_the_right_root_is_not_mentioned(): void
    {
        self::assertSame('', ErrorSuggestionHelper::configFileElsewhere($this->project));
    }

    public function test_a_file_far_above_is_not_mentioned(): void
    {
        $far = $this->project . '/a/b/c/d';
        mkdir($far, 0o777, true);

        self::assertSame('', ErrorSuggestionHelper::configFileElsewhere($far));
        self::assertNotSame('', ErrorSuggestionHelper::configFileElsewhere(dirname($far)));
    }

    /**
     * The warning would come in the place of the message about the missing key.
     */
    public function test_a_directory_out_of_open_basedir_is_no_warning(): void
    {
        $script = $this->project . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'ask.php';
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message));
                echo '[', Gacela\Framework\Exception\ErrorSuggestionHelper::configFileElsewhere(__DIR__), ']';
                PHP,
            var_export(realpath(__DIR__ . '/../../../../vendor') . '/autoload.php', true),
        ));
        $allowed = implode(PATH_SEPARATOR, [realpath(__DIR__ . '/../../../..'), realpath(dirname($script))]);

        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'open_basedir=' . $allowed, $script])) . ' 2>&1', $output);

        self::assertSame('[]', implode("\n", $output));
    }

    /**
     * @param list<mixed> $arguments
     */
    private function messageOf(Closure $read, array $arguments = []): string
    {
        set_error_handler(static fn (int $level, string $message): never => throw new RuntimeException($message), E_USER_DEPRECATED);

        try {
            $read(...$arguments);
        } catch (RuntimeException $runtimeException) {
            return $runtimeException->getMessage();
        } finally {
            restore_error_handler();
        }

        return '';
    }
}
