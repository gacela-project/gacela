<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\AllAppModules;

use ArrayIterator;
use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeFile;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeFinder;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeProblem;
use IteratorIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SplFileInfo;

use function basename;
use function bin2hex;
use function dirname;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function realpath;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

/**
 * Every other check works from the modules discovery found, so a module that
 * was never found is invisible to all of them. `list:modules` names the cause
 * only when *nothing* was discovered -- one broken Facade in fifty leaves
 * forty-nine modules and silence.
 */
final class UndiscoveredFacadeFinderTest extends TestCase
{
    private string $tempDir = '';

    /** @var list<string> */
    private array $createdFiles = [];

    /** @var list<string> */
    private array $createdDirs = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-undiscovered-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);
        $this->createdDirs[] = $this->tempDir;
    }

    protected function tearDown(): void
    {
        // Names exactly what this test created, and refuses to touch anything
        // outside the directory setUp() made.
        $prefix = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-undiscovered-';

        foreach ($this->createdFiles as $file) {
            self::assertStringStartsWith($prefix, $file);
            if (is_file($file)) {
                unlink($file);
            }
        }

        foreach (array_reverse($this->createdDirs) as $dir) {
            self::assertStringStartsWith($prefix, $dir);
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }

        $this->createdFiles = [];
        $this->createdDirs = [];
    }

    /**
     * The fault that costs an investigation: the file is there, the class is
     * named right, and composer cannot map the namespace -- so discovery skips
     * it and nothing anywhere says why.
     */
    #[DataProvider('unloadableBodies')]
    public function test_reports_the_php_error_and_location(string $body, UndiscoveredFacadeProblem $problem): void
    {
        $namespace = 'Unloadable' . bin2hex(random_bytes(4));
        $path = $this->writeModuleFile('Broken', 'BrokenFacade', $namespace);
        file_put_contents($path, "<?php\nnamespace " . $namespace . ";\n" . $body);
        $realPath = realpath($path);
        self::assertIsString($realPath);
        $autoload = static function (string $class) use ($namespace, $path): void {
            if ($class === $namespace . '\\BrokenFacade') {
                require $path;
            }
        };
        spl_autoload_register($autoload);

        try {
            $found = $this->find($path);
            self::assertCount(1, $found);
            self::assertSame($problem, $found[0]->problem);
            self::assertTrue($found[0]->isExplained());
            self::assertStringContainsString($realPath . ':3', $found[0]->reason);
            self::assertSame($found[0]->reason, $this->find($path)[0]->reason);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function test_an_undefined_class_is_retried_after_the_source_is_fixed(): void
    {
        $namespace = 'Repairable' . bin2hex(random_bytes(4));
        $class = $namespace . '\\BrokenFacade';
        $path = $this->writeModuleFile('Broken', 'BrokenFacade', $namespace);
        file_put_contents($path, '<?php namespace ' . $namespace . '; class BrokenFacade extends MissingParent {}');
        $autoload = static function (string $candidate) use ($class, $path): void {
            if ($candidate === $class) {
                require $path;
            }
        };
        spl_autoload_register($autoload);

        try {
            self::assertSame(UndiscoveredFacadeProblem::Failed, $this->find($path)[0]->problem);
            file_put_contents($path, '<?php namespace ' . $namespace . '; class BrokenFacade extends \\Gacela\\Framework\\AbstractFacade {}');
            self::assertSame([], $this->find($path));
            self::assertTrue(class_exists($class, false));
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    /**
     * A second run would end the process with "Cannot redeclare class".
     */
    public function test_a_file_that_declares_another_class_runs_once(): void
    {
        $namespace = 'Renamed' . bin2hex(random_bytes(4));
        $path = $this->writeModuleFile('Legacy', 'LegacyFacade', $namespace);
        file_put_contents($path, '<?php namespace ' . $namespace . '; class Other {}');
        $asked = 0;
        $autoload = static function (string $candidate) use ($namespace, $path, &$asked): void {
            if ($candidate === $namespace . '\\LegacyFacade' && ++$asked === 1) {
                require $path;
            }
        };
        spl_autoload_register($autoload);

        try {
            $found = $this->find((string) realpath($path));
        } finally {
            spl_autoload_unregister($autoload);
        }

        self::assertSame(1, $asked);
        self::assertCount(1, $found);
        self::assertSame(UndiscoveredFacadeProblem::DeclaresOthers, $found[0]->problem);
        self::assertSame('its file declares other classes, not this one', $found[0]->reason);
    }

    /**
     * @return iterable<string, array{string, UndiscoveredFacadeProblem}>
     */
    public static function unloadableBodies(): iterable
    {
        yield 'syntax error' => ['class BrokenFacade extends \\Gacela\\Framework\\AbstractFacade { public function x(): void { if ( } }', UndiscoveredFacadeProblem::SyntaxError];
        yield 'missing parent' => ['class BrokenFacade extends MissingParent {}', UndiscoveredFacadeProblem::Failed];
        yield 'load-time type error' => ['strlen([]); class BrokenFacade extends \\Gacela\\Framework\\AbstractFacade {}', UndiscoveredFacadeProblem::Failed];
    }

    public function test_reports_a_facade_php_cannot_load(): void
    {
        $path = $this->writeModuleFile('Blog', 'BlogFacade', 'Nowhere\\Nothing\\Blog');

        $found = $this->find($path);

        self::assertCount(1, $found);
        self::assertSame(UndiscoveredFacadeProblem::NotLoadable, $found[0]->problem);
        self::assertSame('Nowhere\\Nothing\\Blog\\BlogFacade', $found[0]->className);
        self::assertSame($path, $found[0]->path);
    }

    /**
     * The beginner's version of the same silence: the class loads fine and
     * simply is not a Facade, because the `extends` was never written.
     *
     * The fixture is a plain class on purpose -- one that really extended
     * `AbstractFacade` would be a new module in `tests/`, and module counts are
     * asserted elsewhere.
     */
    public function test_reports_a_facade_that_does_not_extend_abstract_facade(): void
    {
        $path = dirname(__DIR__, 5) . '/tests/Unit/Console/Domain/AllAppModules/Fixtures/Shop/ShopFacade.php';

        $found = $this->find($path);

        self::assertCount(1, $found);
        self::assertSame(UndiscoveredFacadeProblem::NotAFacade, $found[0]->problem);
        self::assertStringEndsWith('Shop\\ShopFacade', $found[0]->className);
    }

    /**
     * A real module is found, so it is not a finding. Without this the two above
     * would pass for a finder that reports every file it is handed.
     */
    public function test_a_real_facade_is_not_reported(): void
    {
        $file = (new ReflectionClass(ConsoleFacade::class))->getFileName();
        self::assertIsString($file);

        self::assertSame([], $this->find($file));
    }

    /**
     * `Facade` is an ordinary word. This finder's own `UndiscoveredFacadeFile` ends
     * in it, and so will a project's `NullFacade` -- reporting those would bury
     * the case worth reading under classes that were never modules. Caught on
     * the first run of this check against gacela's own source.
     */
    public function test_a_class_merely_ending_in_facade_is_not_reported(): void
    {
        $path = $this->writeModuleFile('Blog', 'NullFacade', 'Nowhere\\Nothing\\Blog');

        self::assertSame([], $this->find($path));
    }

    /**
     * A `--short-name` module names the class exactly `Facade`, so the
     * directory-name rule has to admit it.
     */
    public function test_a_short_name_facade_is_still_recognised(): void
    {
        $path = $this->writeModuleFile('Blog', 'Facade', 'Nowhere\\Nothing\\Blog');

        $found = $this->find($path);

        self::assertCount(1, $found);
        self::assertSame(UndiscoveredFacadeProblem::NotLoadable, $found[0]->problem);
    }

    /**
     * The suffix set is configurable, so a project on `addSuffixTypeFacade()`
     * gets the same answer for the name it actually uses.
     */
    public function test_a_configured_suffix_is_recognised_too(): void
    {
        $path = $this->writeModuleFile('Blog', 'BlogPublicApi', 'Nowhere\\Nothing\\Blog');

        $found = $this->find($path, ['Facade', 'PublicApi']);

        self::assertCount(1, $found);
        self::assertSame('Nowhere\\Nothing\\Blog\\BlogPublicApi', $found[0]->className);
    }

    public function test_a_file_that_is_not_php_is_ignored(): void
    {
        $path = $this->writeModuleFile('Blog', 'BlogFacade', 'Nowhere\\Nothing\\Blog');

        self::assertSame([], $this->find($path, ['Facade'], extension: 'txt'));
    }

    /**
     * A directory entry is not a file. Without this the whole guard collapses
     * into its first clause and nothing notices.
     */
    public function test_an_entry_that_is_not_a_file_is_ignored(): void
    {
        $path = $this->writeModuleFile('Blog', 'BlogFacade', 'Nowhere\\Nothing\\Blog');

        self::assertSame([], $this->find($path, isFile: false));
    }

    /**
     * `vendor` is matched as a directory, not as a word: a project directory
     * merely starting with it is its own code and is reported like any other.
     */
    public function test_a_directory_only_starting_with_vendor_is_not_skipped(): void
    {
        $path = $this->writeModuleFile('Blog', 'BlogFacade', 'Nowhere\\Nothing\\Blog', 'vendorish');

        self::assertCount(1, $this->find($path));
    }

    /**
     * Sorted, so two runs of one project agree and a report does not reshuffle
     * itself between them. Every other case here has a single finding, which is
     * an order no ordering can get wrong.
     */
    public function test_findings_are_sorted_by_class_name(): void
    {
        $zebra = $this->writeModuleFile('Zebra', 'ZebraFacade', 'Nowhere\\Nothing\\Zebra');
        $apple = $this->writeModuleFile('Apple', 'AppleFacade', 'Nowhere\\Nothing\\Apple');

        $found = $this->findAll([$zebra, $apple]);

        self::assertSame(
            ['Nowhere\\Nothing\\Apple\\AppleFacade', 'Nowhere\\Nothing\\Zebra\\ZebraFacade'],
            array_map(static fn (UndiscoveredFacadeFile $f): string => $f->className, $found),
        );
    }

    /**
     * An interface, a trait and an abstract class named like a module's Facade
     * all load and are all not modules. Reporting them would be reporting a
     * decision -- and an abstract one is the shape a project's own base facade
     * takes, so it would fire on every project that has one.
     */
    public function test_an_interface_named_like_a_facade_is_not_reported(): void
    {
        self::assertSame([], $this->find($this->fixturePath('Contract', 'ContractFacade')));
    }

    public function test_a_trait_named_like_a_facade_is_not_reported(): void
    {
        self::assertSame([], $this->find($this->fixturePath('Mixin', 'MixinFacade')));
    }

    public function test_an_abstract_class_named_like_a_facade_is_not_reported(): void
    {
        self::assertSame([], $this->find($this->fixturePath('Base', 'BaseFacade')));
    }

    public function test_a_directory_ending_in_vendor_is_not_skipped(): void
    {
        $path = $this->writeModuleFile('Blog', 'BlogFacade', 'Nowhere\\Nothing\\Blog', 'myvendor');

        $found = $this->find($path);

        self::assertCount(1, $found);
        self::assertSame('Nowhere\\Nothing\\Blog\\BlogFacade', $found[0]->className);
    }

    private function fixturePath(string $moduleName, string $className): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Fixtures'
            . DIRECTORY_SEPARATOR . $moduleName
            . DIRECTORY_SEPARATOR . $className . '.php';
    }

    /**
     * @param list<string> $suffixes
     *
     * @return list<UndiscoveredFacadeFile>
     */
    private function find(
        string $path,
        array $suffixes = ['Facade'],
        string $extension = 'php',
        bool $isFile = true,
    ): array {
        return $this->findAll([$path], $suffixes, $extension, $isFile);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $suffixes
     *
     * @return list<UndiscoveredFacadeFile>
     */
    private function findAll(
        array $paths,
        array $suffixes = ['Facade'],
        string $extension = 'php',
        bool $isFile = true,
    ): array {
        $files = [];
        foreach ($paths as $path) {
            $fileInfo = $this->createStub(SplFileInfo::class);
            $fileInfo->method('isFile')->willReturn($isFile);
            $fileInfo->method('getExtension')->willReturn($extension);
            $fileInfo->method('getRealPath')->willReturn($path);
            $fileInfo->method('getFilename')->willReturn(basename($path));
            $files[] = $fileInfo;
        }

        return (new UndiscoveredFacadeFinder(
            new IteratorIterator(new ArrayIterator($files)),
            $suffixes,
        ))->find();
    }

    private function writeModuleFile(
        string $moduleName,
        string $className,
        string $namespace,
        string $parentDir = '',
    ): string {
        $base = $parentDir === ''
            ? $this->tempDir
            : $this->tempDir . DIRECTORY_SEPARATOR . $parentDir;

        if ($parentDir !== '' && !is_dir($base)) {
            mkdir($base, 0777, true);
            $this->createdDirs[] = $base;
        }

        $dir = $base . DIRECTORY_SEPARATOR . $moduleName;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
            $this->createdDirs[] = $dir;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $className . '.php';
        file_put_contents($path, sprintf("<?php\n\nnamespace %s;\n\nclass %s\n{\n}\n", $namespace, $className));
        $this->createdFiles[] = $path;

        return $path;
    }
}
