<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\AllAppModules;

use ArrayIterator;
use FilesystemIterator;
use Gacela\Console\Domain\AllAppModules\AllAppModulesFinder;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\AllAppModules\AppModuleCreator;
use Gacela\Console\Domain\AllAppModules\FacadeAncestry;
use Gacela\Console\Domain\AllAppModules\UndiscoveredFacadeFinder;
use Gacela\Framework\ClassResolver\Config\ConfigResolver;
use Gacela\Framework\ClassResolver\Factory\FactoryResolver;
use Gacela\Framework\ClassResolver\Provider\ProviderResolver;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Util\DirectoryUtil;
use GacelaTest\Unit\Console\Domain\AllAppModules\Fixtures\NotLoaded\ExtendsNonFacadeParent;
use GacelaTest\Unit\Console\Domain\AllAppModules\Fixtures\NotLoaded\ExtendsNothing;
use GacelaTest\Unit\Console\Domain\AllAppModules\Fixtures\NotLoaded\NonFacadeParent;
use IteratorIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

use SplFileInfo;

use function array_map;
use function dirname;
use function file_put_contents;
use function sprintf;
use function strrpos;
use function substr;

final class AllAppModulesFinderTest extends TestCase
{
    protected function setUp(): void
    {
        Gacela::bootstrap(dirname(__DIR__, 5));
    }

    public function test_skips_entries_marked_as_directory(): void
    {
        $fileInfo = $this->createStub(SplFileInfo::class);
        $fileInfo->method('isFile')->willReturn(false);
        $fileInfo->method('getExtension')->willReturn('php');
        $fileInfo->method('getRealPath')->willReturn($this->module1FacadePath());
        $fileInfo->method('getFilename')->willReturn('Module1Facade.php');

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($fileInfo),
            $this->createAppModuleCreator(),
        );

        self::assertSame([], $finder->findAllAppModules(''));
    }

    public function test_skips_vendor_directories_only_when_segment_matches(): void
    {
        $tempDir = $this->createTempModuleDirectory('vendormodule');
        $filePath = $tempDir . '/TempFacade.php';
        $className = 'TempAllAppModulesVendor\\TempFacade';

        $this->writeTempFacadeFile($filePath, $className);
        require_once $filePath;

        $fileInfo = $this->createStub(SplFileInfo::class);
        $fileInfo->method('isFile')->willReturn(true);
        $fileInfo->method('getExtension')->willReturn('php');
        $fileInfo->method('getRealPath')->willReturn($filePath);
        $fileInfo->method('getFilename')->willReturn('TempFacade.php');

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($fileInfo),
            $this->createAppModuleCreator(),
        );

        try {
            $modules = $finder->findAllAppModules('');
            self::assertCount(1, $modules);
            self::assertSame($className, $modules[0]->facadeClass());
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * Each of these loads as a Facade, and discovery reads the source before it
     * asks PHP. What the text check does not recognise is gone from every report.
     */
    #[DataProvider('unusualFacadeSources')]
    public function test_finds_a_facade_written_in_a_less_usual_way(string $className, string $source): void
    {
        $tempDir = $this->createTempModuleDirectory('unusual');
        $filePath = $tempDir . DIRECTORY_SEPARATOR . substr($className, strrpos($className, '\\') + 1) . '.php';
        file_put_contents($filePath, $source);
        require_once $filePath;

        $finder = new AllAppModulesFinder($this->iteratorFor(new SplFileInfo($filePath)), $this->createAppModuleCreator());

        try {
            self::assertSame([$className], array_map(static fn (AppModule $module): string => $module->facadeClass(), $finder->findAllAppModules('')));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusualFacadeSources(): iterable
    {
        yield 'letters outside ASCII' => ['TempUnusual\Über\ÜberFacade', '<?php namespace TempUnusual\Über; class ÜberFacade extends \Gacela\Framework\AbstractFacade {}'];
        yield 'keywords in capitals' => ['TempUnusual\Capital\CapitalFacade', "<?php\nNAMESPACE TempUnusual\\Capital;\nCLASS CapitalFacade EXTENDS \\Gacela\\Framework\\AbstractFacade {}"];
        yield 'comments between the words' => ['TempUnusual\Commented\CommentedFacade', "<?php\nnamespace /* the module */ TempUnusual\\Commented; class CommentedFacade // a Facade\n extends \\Gacela\\Framework\\AbstractFacade {}"];
        yield 'a brace in the comment' => ['TempUnusual\Noted\NotedFacade', "<?php\nnamespace TempUnusual\\Noted; class /* {a} */ NotedFacade // a {Facade}\n # {b}\n extends \\Gacela\\Framework\\AbstractFacade {}"];
        yield 'a braced namespace' => ['TempUnusual\Braced\BracedFacade', "<?php\nnamespace TempUnusual\\Braced\n{\nclass BracedFacade extends \\Gacela\\Framework\\AbstractFacade {}\n}"];
    }

    public function test_a_parent_directory_ending_in_vendor_is_scanned(): void
    {
        $tempDir = $this->createTempModuleDirectory('myvendor');
        $filePath = $tempDir . DIRECTORY_SEPARATOR . 'TempFacade.php';
        $className = 'TempAllAppModulesMyVendor\\TempFacade';
        $this->writeTempFacadeFile($filePath, $className);
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS)),
            $this->createAppModuleCreator(),
        );

        try {
            $modules = $finder->findAllAppModules('');
            self::assertCount(1, $modules);
            self::assertSame($className, $modules[0]->facadeClass());
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * `RealFacade extends ProjectBaseFacade extends AbstractFacade` is a normal
     * shape, and comparing the immediate parent by name dropped every module
     * built that way from list, doctor, graph and cache-warm.
     */
    public function test_finds_a_facade_that_extends_abstract_facade_indirectly(): void
    {
        $tempDir = $this->createTempModuleDirectory('indirectmodule');
        $filePath = $tempDir . '/IndirectFacade.php';
        $className = 'TempAllAppModulesIndirect\\IndirectFacade';

        file_put_contents($filePath, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace TempAllAppModulesIndirect;

            use Gacela\Framework\AbstractFacade;

            abstract class ProjectBaseFacade extends AbstractFacade
            {
            }

            final class IndirectFacade extends ProjectBaseFacade
            {
            }
            PHP);
        require_once $filePath;

        $fileInfo = $this->createStub(SplFileInfo::class);
        $fileInfo->method('isFile')->willReturn(true);
        $fileInfo->method('getExtension')->willReturn('php');
        $fileInfo->method('getRealPath')->willReturn($filePath);
        $fileInfo->method('getFilename')->willReturn('IndirectFacade.php');

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($fileInfo),
            $this->createAppModuleCreator(),
        );

        try {
            $modules = $finder->findAllAppModules('');
            self::assertCount(1, $modules);
            self::assertSame($className, $modules[0]->facadeClass());
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * Discovery accepts by inheritance, not by name: nothing here looks at the
     * filename suffix, so a class descending from `AbstractFacade` is a module
     * whatever it is called. The empty report used to say the opposite -- "the
     * filename carries the suffix" -- which sends a reader whose module is
     * missing to rename files that were never the cause.
     *
     * The suffix does decide other things (which files the undiscovered-facades
     * check looks at, how the pillars of a found module are resolved), so the
     * contract is pinned here rather than left to the wording of a message.
     */
    public function test_a_facade_is_found_even_when_its_filename_carries_no_suffix(): void
    {
        $tempDir = $this->createTempModuleDirectory('nosuffix');
        $filePath = $tempDir . '/Whatever.php';
        $className = 'TempAllAppModulesNoSuffix\\Whatever';

        $this->writeTempFacadeFile($filePath, $className);
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($filePath, 'Whatever.php')),
            $this->createAppModuleCreator(),
        );

        try {
            $modules = $finder->findAllAppModules('');

            self::assertCount(1, $modules);
            self::assertSame($className, $modules[0]->facadeClass());
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * The other half of the same contract, and the half the old wording was
     * groping at: the class name comes from the *filename*, so a file whose
     * declared class is named something else is invisible to discovery even
     * though the class itself loads perfectly well.
     */
    public function test_a_facade_whose_class_name_does_not_match_its_filename_is_not_found(): void
    {
        $tempDir = $this->createTempModuleDirectory('mismatch');
        $filePath = $tempDir . '/Mismatch.php';

        // Declares TempAllAppModulesMismatch\DifferentName, not ...\Mismatch.
        $this->writeTempFacadeFile($filePath, 'TempAllAppModulesMismatch\\DifferentName');
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($filePath, 'Mismatch.php')),
            $this->createAppModuleCreator(),
        );

        try {
            // The class is loaded, so this can only be the filename deciding.
            self::assertTrue(class_exists('TempAllAppModulesMismatch\\DifferentName', false));
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * Widening to "any descendant" must not widen to "any class at all".
     */
    public function test_a_class_that_does_not_extend_abstract_facade_is_not_a_module(): void
    {
        $tempDir = $this->createTempModuleDirectory('notafacade');
        $filePath = $tempDir . '/PlainFacade.php';

        file_put_contents($filePath, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace TempAllAppModulesPlain;

            final class PlainFacade
            {
            }
            PHP);
        require_once $filePath;

        $fileInfo = $this->createStub(SplFileInfo::class);
        $fileInfo->method('isFile')->willReturn(true);
        $fileInfo->method('getExtension')->willReturn('php');
        $fileInfo->method('getRealPath')->willReturn($filePath);
        $fileInfo->method('getFilename')->willReturn('PlainFacade.php');

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($fileInfo),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    public function test_skips_dotfile_php_configs(): void
    {
        $tempDir = $this->createTempModuleDirectory('dotfile');
        $filePath = $tempDir . '/.php-cs-fixer.dist.php';
        file_put_contents($filePath, "<?php\n\nreturn [];\n");

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        $finder = new AllAppModulesFinder($iterator, $this->createAppModuleCreator());

        set_error_handler(static function (int $errno, string $errstr): bool {
            throw new RuntimeException('PHP error: ' . $errstr);
        });

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            restore_error_handler();
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * A PHP file with no `namespace` declaration still yields a class name, so
     * both halves of the guard have to be able to reject on their own.
     */
    public function test_skips_a_php_file_that_declares_no_namespace(): void
    {
        $tempDir = $this->createTempModuleDirectory('nonamespace');
        $filePath = $tempDir . '/NamespacelessFacade.php';
        file_put_contents($filePath, "<?php\n\nreturn [];\n");

        $fileInfo = $this->createStub(SplFileInfo::class);
        $fileInfo->method('isFile')->willReturn(true);
        $fileInfo->method('getExtension')->willReturn('php');
        $fileInfo->method('getRealPath')->willReturn($filePath);
        $fileInfo->method('getFilename')->willReturn('NamespacelessFacade.php');

        $finder = new AllAppModulesFinder($this->iteratorFor($fileInfo), $this->createAppModuleCreator());

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * A facade in the global namespace passes the class-name half of the guard
     * *and* class_exists(), so only the namespace half can reject it. Gacela
     * resolves pillars by namespace; a module without one has nothing to scan.
     */
    public function test_skips_a_facade_declared_in_the_global_namespace(): void
    {
        $tempDir = $this->createTempModuleDirectory('rootnamespace');
        $filePath = $tempDir . '/TempRootFacade.php';
        file_put_contents($filePath, <<<'PHP'
            <?php

            declare(strict_types=1);

            final class TempRootFacade extends Gacela\Framework\AbstractFacade
            {
            }
            PHP);
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($filePath, 'TempRootFacade.php')),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * The filter is written the way a path is (`Foo/Bar`) but matched against a
     * namespace, so the separators have to be translated first.
     */
    public function test_a_filter_written_with_slashes_matches_the_namespace(): void
    {
        $tempDir = $this->createTempModuleDirectory('slashfilter');
        $filePath = $tempDir . '/SlashFilterFacade.php';
        $className = 'TempSlashFilter\\Inner\\SlashFilterFacade';

        $this->writeTempFacadeFile($filePath, $className);
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($filePath, 'SlashFilterFacade.php')),
            $this->createAppModuleCreator(),
        );

        try {
            $modules = $finder->findAllAppModules('TempSlashFilter/Inner');

            self::assertCount(1, $modules);
            self::assertSame($className, $modules[0]->facadeClass());
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * A file the finder must skip only because of its extension: the class it
     * declares is loaded, so anything else about it would make it a module.
     */
    public function test_skips_a_loadable_facade_stored_in_a_non_php_file(): void
    {
        $tempDir = $this->createTempModuleDirectory('textextension');
        $filePath = $tempDir . '/TextFacade.txt';

        $this->writeTempFacadeFile($filePath, 'TempTextExtension\\TextFacade');
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($filePath, 'TextFacade.txt', 'txt')),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * Counterpart to the `vendormodule` case: a real `vendor/` path segment is
     * skipped even when the file behind it is a perfectly loadable facade.
     */
    public function test_skips_a_loadable_facade_inside_a_vendor_directory(): void
    {
        $tempDir = $this->createTempModuleDirectory('vendor');
        $filePath = $tempDir . '/VendorFacade.php';

        $this->writeTempFacadeFile($filePath, 'TempVendorSegment\\VendorFacade');
        require_once $filePath;

        $finder = new AllAppModulesFinder(
            // The guard looks for `vendor` . DIRECTORY_SEPARATOR in the real
            // path, so the separator has to be the platform's own one.
            $this->iteratorFor($this->fileInfoFor(
                str_replace('/', DIRECTORY_SEPARATOR, $filePath),
                'VendorFacade.php',
            )),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * The file is never required, so its namespace and class name parse but the
     * class itself cannot be autoloaded -- reflecting over it would blow up.
     */
    public function test_skips_a_php_file_whose_class_cannot_be_autoloaded(): void
    {
        $tempDir = $this->createTempModuleDirectory('notautoloadable');
        $filePath = $tempDir . '/UnloadableFacade.php';

        $this->writeTempFacadeFile($filePath, 'TempNotAutoloadable\\UnloadableFacade');

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($filePath, 'UnloadableFacade.php')),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * The skip itself, which the module list cannot show.
     *
     * A class that extends nothing is not a Facade, so asserting "no module
     * came back" passes whether or not the file was ever opened -- the guard is
     * an optimisation, and its result is identical to not having it. What is
     * observable is that the class is never *loaded*: this fixture is
     * autoloadable and named only as a string, so it is declared after
     * discovery exactly when the guard is missing.
     */
    public function test_a_file_that_extends_nothing_is_never_loaded(): void
    {
        // ::class is resolved at compile time and autoloads nothing, so naming
        // the fixture this way does not itself spoil the observation.
        $className = ExtendsNothing::class;
        $path = __DIR__ . '/Fixtures/NotLoaded/ExtendsNothing.php';

        self::assertFalse(
            class_exists($className, false),
            'something already loaded the fixture, so this test cannot see the difference',
        );

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($path, 'ExtendsNothing.php')),
            $this->createAppModuleCreator(),
        );

        self::assertSame([], $finder->findAllAppModules(''));
        self::assertFalse(
            class_exists($className, false),
            'discovery loaded a class whose file declares nothing that extends anything',
        );

        // Last, because it loads the class: without it a deleted fixture would
        // be "not loaded" both times and this would pass for nothing.
        self::assertTrue(class_exists($className), 'the fixture is gone, so nothing above was observed');
    }

    public function test_a_class_whose_parent_chain_never_reaches_abstract_facade_is_never_loaded(): void
    {
        $className = ExtendsNonFacadeParent::class;
        $parentName = NonFacadeParent::class;
        $path = __DIR__ . '/Fixtures/NotLoaded/ExtendsNonFacadeParent.php';

        self::assertFalse(
            class_exists($className, false) || class_exists($parentName, false),
            'something already loaded the fixtures, so this test cannot see the difference',
        );

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($path, 'ExtendsNonFacadeParent.php')),
            $this->createAppModuleCreator(),
            FacadeAncestry::fromRegisteredAutoloaders(),
        );

        self::assertSame([], $finder->findAllAppModules(''));
        self::assertFalse(class_exists($className, false), 'discovery loaded the class');
        self::assertFalse(class_exists($parentName, false), 'discovery loaded the parent');

        self::assertTrue(class_exists($className), 'the fixture is gone, so nothing above was observed');
    }

    /**
     * A file where nothing extends anything cannot hold a Facade, so it is
     * never loaded. This is the cheap half of the filter and the safe one.
     */
    public function test_a_file_where_no_class_extends_anything_is_not_a_module(): void
    {
        $dir = $this->createTempModuleDirectory('NoExtends');
        $path = $dir . '/PlainFacade.php';
        file_put_contents($path, "<?php\n\nnamespace TempNoExtends;\n\nfinal class PlainFacade\n{\n}\n");

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($path, 'PlainFacade.php')),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertSame([], $finder->findAllAppModules(''));
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * The dangerous half. A pattern that missed an `extends` would drop the
     * module from list, doctor, graph and cache-warm without saying so, which
     * is the fault this finder's history is full of -- so the shapes that are
     * legal but unusual are pinned rather than assumed.
     *
     * @param non-empty-string $declaration
     */
    #[DataProvider('unusualExtendsProvider')]
    public function test_a_facade_is_found_however_its_extends_is_written(string $declaration, string $className): void
    {
        $dir = $this->createTempModuleDirectory('OddExtends');
        $path = $dir . '/' . $className . '.php';
        file_put_contents($path, sprintf(
            "<?php\n\nnamespace TempOddExtends;\n\nuse Gacela\\Framework\\AbstractFacade;\n\n%s\n{\n}\n",
            $declaration,
        ));
        require_once $path;

        $finder = new AllAppModulesFinder(
            $this->iteratorFor($this->fileInfoFor($path, $className . '.php')),
            $this->createAppModuleCreator(),
        );

        try {
            self::assertCount(1, $finder->findAllAppModules(''), $declaration);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public static function unusualExtendsProvider(): iterable
    {
        yield 'plain' => ['final class OddPlainFacade extends AbstractFacade', 'OddPlainFacade'];

        // `\s+` has to span newlines, or a long declaration wrapped by a
        // formatter stops being a module.
        yield 'extends on its own line' => [
            "final class OddWrappedFacade\n    extends AbstractFacade",
            'OddWrappedFacade',
        ];

        // Nothing is anchored to the start of a line, so a modifier or an
        // attribute in front does not hide the declaration.
        yield 'attribute on the same line' => [
            '#[\Attribute] final class OddAttributedFacade extends AbstractFacade',
            'OddAttributedFacade',
        ];

        yield 'fully qualified parent' => [
            'final class OddFqcnFacade extends \Gacela\Framework\AbstractFacade',
            'OddFqcnFacade',
        ];
    }

    #[DataProvider('namespaceDeclarations')]
    public function test_namespace_statement_shapes_are_discovered(string $shape, string $template): void
    {
        $dir = $this->createTempModuleDirectory('Shape');
        $path = $dir . DIRECTORY_SEPARATOR . 'ShapeFacade.php';
        $namespace = 'TempAllAppModulesNamespace' . $shape;
        file_put_contents($path, str_replace('$NAMESPACE$', $namespace, $template));
        require_once $path;

        $file = $this->fileInfoFor($path, 'ShapeFacade.php');
        $finder = new AllAppModulesFinder($this->iteratorFor($file), $this->createAppModuleCreator());
        try {
            $modules = $finder->findAllAppModules('');
            self::assertCount(1, $modules);
            self::assertSame($namespace . '\\ShapeFacade', $modules[0]->facadeClass());
            self::assertSame([], (new UndiscoveredFacadeFinder($this->iteratorFor($file), ['Facade']))->find());
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function namespaceDeclarations(): iterable
    {
        yield 'quoted' => ['Quoted', <<<'PHP'
            <?php
            /** Moved from namespace Legacy\Shape; before 2.0. */
            namespace $NAMESPACE$;
            final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}
            PHP];
        yield 'braced' => ['Braced', <<<'PHP'
            <?php
            namespace $NAMESPACE$ {
                final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}
            }
            PHP];
        yield 'inline' => ['Inline', '<?php namespace $NAMESPACE$; final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}'];
        yield 'inline strict' => ['InlineStrict', '<?php declare(strict_types=1); namespace $NAMESPACE$; final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}'];
        yield 'inline license' => ['InlineLicense', '<?php /* license */ namespace $NAMESPACE$; final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}'];
        yield 'inline strict with comment' => ['InlineStrictComment', '<?php declare(strict_types=1); /* license */ namespace $NAMESPACE$; final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}'];
        yield 'quoted opening tag' => ['QuotedTag', <<<'PHP'
            <?php
            /** Example: <?php namespace Legacy\Shape; */
            namespace $NAMESPACE$;
            final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}
            PHP];
        yield 'bare namespace in a comment' => ['BareComment', <<<'PHP'
            <?php
            /*
            namespace Legacy\Shape;
            */
            namespace $NAMESPACE$;
            final class ShapeFacade extends \Gacela\Framework\AbstractFacade {}
            PHP];
    }

    private function fileInfoFor(string $path, string $filename, string $extension = 'php'): SplFileInfo
    {
        $fileInfo = $this->createStub(SplFileInfo::class);
        $fileInfo->method('isFile')->willReturn(true);
        $fileInfo->method('getExtension')->willReturn($extension);
        $fileInfo->method('getRealPath')->willReturn($path);
        $fileInfo->method('getFilename')->willReturn($filename);

        return $fileInfo;
    }

    private function iteratorFor(SplFileInfo ...$files): IteratorIterator
    {
        return new IteratorIterator(new ArrayIterator($files));
    }

    private function module1FacadePath(): string
    {
        return dirname(__DIR__, 4) . '/Integration/Console/AllAppModules/Domain/Module1/Module1Facade.php';
    }

    private function createTempModuleDirectory(string $directoryName): string
    {
        $tempDir = sys_get_temp_dir() . '/gacela_all_modules_' . uniqid('', true);
        $targetDir = $tempDir . '/' . $directoryName;
        mkdir($targetDir, 0777, true);

        return $targetDir;
    }

    private function writeTempFacadeFile(string $filePath, string $className): void
    {
        $namespace = substr($className, 0, strrpos($className, '\\'));
        $classBasename = substr($className, strrpos($className, '\\') + 1);
        $template = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Gacela\\Framework\\AbstractFacade;

final class {$classBasename} extends AbstractFacade
{
}
PHP;

        file_put_contents($filePath, $template);
    }

    private function removeDirectory(string $directory): void
    {
        // The temp module dir lives inside a uniquely named parent; remove the whole parent.
        DirectoryUtil::removeDir(dirname($directory));
    }

    private function createAppModuleCreator(): AppModuleCreator
    {
        return new AppModuleCreator(
            new FactoryResolver(),
            new ConfigResolver(),
            new ProviderResolver(),
        );
    }
}
