<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\ClassLoading;

use ArrayIterator;
use Closure;
use Composer\Autoload\ClassLoader;
use Countable;
use Gacela\Console\Domain\AllAppModules\AllAppModulesFinder;
use Gacela\Console\Domain\AllAppModules\AppModuleCreator;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeFinder;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Console\Domain\ProjectEvents\ProjectEventFinder;
use Gacela\Framework\ClassResolver\Config\ConfigResolver;
use Gacela\Framework\ClassResolver\Factory\FactoryResolver;
use Gacela\Framework\ClassResolver\Provider\ProviderResolver;
use IteratorIterator;
use OuterIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

use function dirname;
use function file_put_contents;
use function is_file;
use function mkdir;
use function realpath;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class ScannedClassTest extends TestCase
{
    private string $namespace = '';

    private string $directory = '';

    private string $file = '';

    protected function setUp(): void
    {
        $this->namespace = uniqid('SeveralClasses');
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $this->namespace . DIRECTORY_SEPARATOR . 'Several';
        mkdir($this->directory, 0777, true);
        $path = $this->directory . DIRECTORY_SEPARATOR . 'SeveralFacade.php';
        file_put_contents($path, '<?php namespace ' . $this->namespace . '\Several;'
            . ' use Gacela\Framework\Event\GacelaEventInterface;'
            . ' class First extends \RuntimeException {} class Second extends First {}');
        $this->file = (string) realpath($path);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        rmdir($this->directory);
        rmdir(dirname($this->directory));
    }

    /**
     * The autoloader finds the file by the name of the class, and would run it
     * a second time: "Cannot redeclare class", which ends the process.
     *
     * @param Closure(OuterIterator<int, SplFileInfo>): mixed $scan
     */
    #[DataProvider('scans')]
    public function test_a_file_that_already_ran_is_not_loaded_again(Closure $scan): void
    {
        require_once $this->file;

        self::assertNotContains($this->nameOfFile(), $this->classesAskedFor($scan));
    }

    /**
     * @param Closure(OuterIterator<int, SplFileInfo>): mixed $scan
     */
    #[DataProvider('scans')]
    public function test_a_file_that_did_not_run_yet_is_loaded(Closure $scan): void
    {
        self::assertContains($this->nameOfFile(), $this->classesAskedFor($scan));
    }

    /**
     * @return iterable<string, array{Closure(OuterIterator<int, SplFileInfo>): mixed}>
     */
    public static function scans(): iterable
    {
        yield 'modules' => [static fn (OuterIterator $files): array => (new AllAppModulesFinder(
            $files,
            new AppModuleCreator(new FactoryResolver(), new ConfigResolver(), new ProviderResolver()),
        ))->findAllAppModules('')];
        yield 'undiscovered facades' => [static fn (OuterIterator $files): array => (new UndiscoveredFacadeFinder($files, ['Facade']))->find()];
        yield 'project events' => [static fn (OuterIterator $files): array => (new ProjectEventFinder($files))->find()];
    }

    /**
     * The first run stopped at a parent that was missing. Nothing was declared,
     * so the file can run again once the parent is there.
     */
    public function test_a_file_that_ran_and_declared_nothing_can_be_loaded(): void
    {
        file_put_contents($this->file, '<?php return [];');
        require $this->file;

        self::assertTrue(ScannedClass::canBeLoaded($this->nameOfFile(), $this->file));
    }

    public function test_a_file_that_declared_only_a_function_cannot_be_loaded(): void
    {
        file_put_contents($this->file, '<?php namespace ' . $this->namespace . '; function helper(): void {}');
        require $this->file;

        self::assertFalse(ScannedClass::canBeLoaded($this->nameOfFile(), $this->file));
    }

    /**
     * The list of included files keeps the path as it was written, and a scan
     * asks with the real one.
     */
    public function test_a_file_that_ran_through_a_symlink_is_recognised(): void
    {
        $link = $this->directory . DIRECTORY_SEPARATOR . 'link.php';
        if (!@symlink($this->file, $link)) {
            self::markTestSkipped('Symlinks are not available here.');
        }

        try {
            require $link;
        } finally {
            unlink($link);
        }

        self::assertFalse(ScannedClass::canBeLoaded($this->nameOfFile(), $this->file));
    }

    public function test_a_file_that_ran_under_another_letter_case_is_recognised(): void
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'severalfacade.php';
        if (!is_file($path)) {
            self::markTestSkipped('This disk tells letter cases apart.');
        }

        require $path;

        self::assertFalse(ScannedClass::canBeLoaded($this->nameOfFile(), $this->file));
    }

    /**
     * Linux gives the inode of a deleted file to the next new one.
     */
    public function test_a_new_file_is_not_taken_for_a_deleted_one_that_ran(): void
    {
        $first = $this->directory . DIRECTORY_SEPARATOR . 'First.php';
        $second = $this->directory . DIRECTORY_SEPARATOR . 'Second.php';
        file_put_contents($first, '<?php namespace ' . $this->namespace . '; class RanAndGone {}');
        require $first;
        self::assertFalse(ScannedClass::canBeLoaded($this->namespace . '\First', (string) realpath($first)));
        unlink($first);

        file_put_contents($second, '<?php return [];');
        try {
            self::assertTrue(ScannedClass::canBeLoaded($this->namespace . '\Second', (string) realpath($second)));
        } finally {
            unlink($second);
        }
    }

    /**
     * A cache file is included and deleted in one process.
     */
    public function test_an_included_file_that_is_gone_raises_no_warning(): void
    {
        $gone = $this->directory . DIRECTORY_SEPARATOR . 'gone.php';
        file_put_contents($gone, '<?php return [];');
        require $gone;
        unlink($gone);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            ScannedClass::canBeLoaded($this->nameOfFile(), $this->file);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    /**
     * The first scan runs the file, which declares one class and then fails.
     * The next one cannot run it again, and has to repeat why it failed.
     */
    public function test_the_reason_of_a_file_that_failed_half_way_is_kept(): void
    {
        file_put_contents($this->file, '<?php namespace ' . $this->namespace . '\Several;'
            . ' class Helper {} class SeveralFacade extends \App\Missing\BaseFacade {}');
        $load = fn (string $class): mixed => $class === $this->nameOfFile() ? require $this->file : null;
        $files = fn (): IteratorIterator => new IteratorIterator(new ArrayIterator([new SplFileInfo($this->file)]));

        spl_autoload_register($load);
        try {
            (new UndiscoveredFacadeFinder($files(), ['Facade']))->find();
            $second = (new UndiscoveredFacadeFinder($files(), ['Facade']))->find();
        } finally {
            spl_autoload_unregister($load);
        }

        self::assertCount(1, $second);
        self::assertStringContainsString('App\Missing\BaseFacade', (string) $second[0]->reason);
    }

    /**
     * Names out of a configuration, which may be old, wrong or empty.
     */
    #[TestWith([self::class, true])]
    #[TestWith(['\\' . Countable::class, true])]
    #[TestWith(['App\\NoSuchClass', false])]
    #[TestWith(['', false])]
    #[TestWith(['\\', false])]
    public function test_a_name_exists_when_it_is_a_class_or_an_interface(string $name, bool $expected): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            self::assertSame($expected, ScannedClass::exists($name));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    public function test_a_name_whose_file_ran_with_other_classes_does_not_exist(): void
    {
        $loader = new ClassLoader($this->directory);
        $loader->addPsr4($this->namespace . '\\', dirname($this->directory));
        $loader->register();

        try {
            self::assertFalse(ScannedClass::wouldRunAgain($this->nameOfFile()));
            self::assertFalse(ScannedClass::exists($this->nameOfFile()));
            self::assertTrue(ScannedClass::wouldRunAgain($this->nameOfFile()));
            self::assertFalse(ScannedClass::exists($this->nameOfFile()));
        } finally {
            $loader->unregister();
        }
    }

    public function test_a_class_its_own_file_declared_can_be_loaded(): void
    {
        self::assertTrue(ScannedClass::canBeLoaded(self::class, __FILE__));
    }

    /**
     * @param Closure(OuterIterator<int, SplFileInfo>): mixed $scan
     *
     * @return list<string>
     */
    private function classesAskedFor(Closure $scan): array
    {
        $asked = [];
        $autoloader = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };

        spl_autoload_register($autoloader);
        try {
            $scan(new IteratorIterator(new ArrayIterator([new SplFileInfo($this->file)])));
        } finally {
            spl_autoload_unregister($autoloader);
        }

        return $asked;
    }

    private function nameOfFile(): string
    {
        return $this->namespace . '\Several\SeveralFacade';
    }
}
