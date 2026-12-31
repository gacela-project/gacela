<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\ClassLoading;

use Gacela\Console\Domain\ClassLoading\ScannedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

use function array_reverse;
use function file_put_contents;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class ScannedFileTest extends TestCase
{
    private string $root;

    /** @var list<string> */
    private array $directories = [];

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('gacela-scanned-file-', true);
        $this->createDirectory($this->root);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }

        foreach (array_reverse($this->directories) as $directory) {
            rmdir($directory);
        }
    }

    public function test_a_php_file_of_the_project_is_read(): void
    {
        $file = $this->createFile('BlogFacade.php');

        self::assertSame(realpath($file), ScannedFile::pathOf(new SplFileInfo($file)));
    }

    #[DataProvider('provideIgnoredNames')]
    public function test_any_other_file_is_not_read(string $name): void
    {
        self::assertNull(ScannedFile::pathOf(new SplFileInfo($this->createFile($name))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideIgnoredNames(): iterable
    {
        yield 'another extension' => ['services.yaml'];
        yield 'hidden' => ['.php-cs-fixer.php'];
    }

    public function test_a_file_under_vendor_is_not_read(): void
    {
        $this->createDirectory($this->root . DIRECTORY_SEPARATOR . 'vendor');
        $file = $this->createFile('vendor' . DIRECTORY_SEPARATOR . 'BlogFacade.php');

        self::assertNull(ScannedFile::pathOf(new SplFileInfo($file)));
    }

    public function test_a_directory_or_a_missing_file_is_not_read(): void
    {
        $this->createDirectory($this->root . DIRECTORY_SEPARATOR . 'Blog.php');

        self::assertNull(ScannedFile::pathOf(new SplFileInfo($this->root . DIRECTORY_SEPARATOR . 'Blog.php')));
        self::assertNull(ScannedFile::pathOf(new SplFileInfo($this->root . DIRECTORY_SEPARATOR . 'Missing.php')));
    }

    public function test_the_class_name_is_the_filename_up_to_the_first_dot(): void
    {
        self::assertSame('BlogFacade', ScannedFile::classNameOf(new SplFileInfo('src/Blog/BlogFacade.php')));
        self::assertSame('BlogFacade', ScannedFile::classNameOf(new SplFileInfo('BlogFacade.inc.php')));
        self::assertSame('BlogFacade', ScannedFile::classNameOf(new SplFileInfo('BlogFacade')));
    }

    private function createDirectory(string $directory): void
    {
        mkdir($directory);
        $this->directories[] = $directory;
    }

    private function createFile(string $name): string
    {
        $file = $this->root . DIRECTORY_SEPARATOR . $name;
        file_put_contents($file, '<?php');
        $this->files[] = $file;

        return $file;
    }
}
