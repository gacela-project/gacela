<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\FileContent;

use Gacela\Console\Domain\FileContent\TestSuiteDirectories;
use GacelaTest\Feature\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;

/**
 * Each case was run through `phpunit --list-tests` too.
 */
final class TestSuiteDirectoriesTest extends TestCase
{
    private const TESTS = 'src/Shop/Cart/Tests';

    private string $root = '';

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-suites-' . bin2hex(random_bytes(4));
        mkdir($root . '/' . self::TESTS, 0o777, true);
        mkdir($root . '/src/Sh', 0o777, true);
        $this->root = (string) realpath($root);
    }

    protected function tearDown(): void
    {
        DirectoryUtil::removeDir($this->root);
    }

    #[DataProvider('suites')]
    public function test_it_agrees_with_phpunit(string $suites, bool $isCovered, string $attributes = ''): void
    {
        $this->write('phpunit.xml', $suites, $attributes);

        self::assertSame($isCovered ? null : 'phpunit.xml', (new TestSuiteDirectories($this->root))->fileWithout(self::TESTS));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool, 2?: string}>
     */
    public static function suites(): iterable
    {
        yield 'another directory' => ['<testsuite name="unit"><directory>tests</directory></testsuite>', false];
        yield 'a directory with the same start' => ['<testsuite name="unit"><directory>src/Sh</directory></testsuite>', false];
        yield 'commented out' => ['<testsuite name="unit"><!-- <directory>src</directory> --></testsuite>', false];
        yield 'one level of two' => ['<testsuite name="unit"><directory>src/*/Tests</directory></testsuite>', false];
        yield 'a suite that a plain run leaves out' => [
            '<testsuite name="unit"><directory>tests</directory></testsuite><testsuite name="modules"><directory>src</directory></testsuite>',
            false,
            'defaultTestSuite="unit"',
        ];

        yield 'its parent' => ["<testsuite name=\"unit\"><directory suffix=\"Test.php\">\n  src/\n</directory></testsuite>", true];
        yield 'with a dot' => ['<testsuite name="unit"><directory>./src</directory></testsuite>', true];
        yield 'one pattern for each level' => ['<testsuite name="unit"><directory>src/*/*/Tests</directory></testsuite>', true];
        yield 'a pattern for any depth' => ['<testsuite name="unit"><directory>src/**/Tests</directory></testsuite>', true];
        yield 'a pattern after a dot' => ['<testsuite name="unit"><directory>./src/*/./*/Tests</directory></testsuite>', true];
        yield 'a pattern with letters' => ['<testsuite name="unit"><directory>src/[A-Z]*/Cart</directory></testsuite>', true];
        yield 'a pattern for any depth, here none' => ['<testsuite name="unit"><directory>src/Shop/Cart/**/Tests</directory></testsuite>', true];
        yield 'an attribute with a bracket' => ['<testsuite name="unit"><directory phpVersion="8.3.0" phpVersionOperator=">=">src</directory></testsuite>', true];
        yield 'an absolute path' => ['<testsuite name="unit"><directory>ROOT/src</directory></testsuite>', true];
        yield 'a suite that a plain run includes' => ['<testsuite name="unit"><directory>tests</directory></testsuite><testsuite name="modules"><directory>src</directory></testsuite>', true, 'defaultTestSuite="unit,modules"'];
    }

    public function test_the_first_file_that_phpunit_finds_counts(): void
    {
        $this->write('phpunit.xml.dist', '<testsuite name="unit"><directory>src</directory></testsuite>');
        $directories = new TestSuiteDirectories($this->root);
        self::assertNull($directories->fileWithout(self::TESTS));

        $this->write('phpunit.dist.xml', '<testsuite name="unit"><directory>tests</directory></testsuite>');
        self::assertSame('phpunit.dist.xml', $directories->fileWithout(self::TESTS));

        $this->write('phpunit.xml', '<testsuite name="unit"><directory>src</directory></testsuite>');
        self::assertNull($directories->fileWithout($this->root . '/' . self::TESTS));
    }

    public function test_the_directory_can_be_absolute(): void
    {
        $this->write('phpunit.xml', '<testsuite name="unit"><directory>tests</directory></testsuite>');

        self::assertSame('phpunit.xml', (new TestSuiteDirectories($this->root))->fileWithout(__DIR__));
    }

    public function test_a_file_that_cannot_be_read_tells_nothing(): void
    {
        file_put_contents($this->root . '/phpunit.xml', '<phpunit><testsuites>');

        self::assertNull((new TestSuiteDirectories($this->root))->fileWithout(self::TESTS));
    }

    private function write(string $file, string $suites, string $attributes = ''): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . $file, sprintf(
            '<phpunit %s><testsuites>%s</testsuites><source><include><directory>src</directory></include></source></phpunit>',
            $attributes,
            str_replace('ROOT', $this->root, $suites),
        ));
    }
}
