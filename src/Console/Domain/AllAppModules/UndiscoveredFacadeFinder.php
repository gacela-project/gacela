<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use Gacela\Console\Domain\ClassLoading\ClassLoadFailures;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Framework\AbstractFacade;
use OuterIterator;
use ParseError;
use ReflectionClass;
use SplFileInfo;
use Throwable;

use function class_exists;
use function dirname;
use function enum_exists;
use function interface_exists;
use function max;
use function str_starts_with;
use function strlen;
use function trait_exists;

/**
 * Files named like a Facade that discovery did not turn into a module.
 *
 * Every other check starts from the modules discovery *found*, so a module that
 * was never found is invisible to all of them -- including the directory scan
 * in `FilenameMismatchCheck`, which walks the directory of each discovered
 * module. One broken Facade in fifty leaves forty-nine modules and no warning
 * anywhere; the empty-listing hint only appears when *nothing* was found.
 */
final class UndiscoveredFacadeFinder
{
    private const string DECLARES_OTHER_CLASSES = 'its file declares other classes, not this one';

    /**
     * @param OuterIterator<array-key, SplFileInfo> $fileIterator
     * @param list<string> $facadeSuffixes
     * @param list<string> $prefixes the namespaces in `autoload` of the project
     * @param list<string> $devPrefixes the ones in `autoload-dev`
     */
    public function __construct(
        private readonly OuterIterator $fileIterator,
        private readonly array $facadeSuffixes,
        private readonly array $prefixes = [],
        private readonly array $devPrefixes = [],
    ) {
    }

    /**
     * @return list<UndiscoveredFacadeFile>
     */
    public function find(): array
    {
        $found = [];

        /** @var SplFileInfo $fileInfo */
        foreach ($this->fileIterator as $fileInfo) {
            $undiscovered = $this->inspect($fileInfo);
            if ($undiscovered instanceof UndiscoveredFacadeFile) {
                $found[$undiscovered->className] = $undiscovered;
            }
        }

        uksort($found, static fn (string $a, string $b): int => $a <=> $b);

        return array_values($found);
    }

    private function inspect(SplFileInfo $fileInfo): ?UndiscoveredFacadeFile
    {
        $realPath = $fileInfo->getRealPath();

        if ($realPath === false
            || !$fileInfo->isFile()
            || $fileInfo->getExtension() !== 'php'
            || str_starts_with($fileInfo->getFilename(), '.')
            || str_contains($realPath, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        $className = $this->classNameOf($fileInfo);
        if ($className === '' || !$this->looksLikeModuleFacade($className, $realPath)) {
            return null;
        }

        $namespace = $this->namespaceOf($realPath);
        if ($namespace === '') {
            return null;
        }

        $fullyQualifiedClassName = $namespace . '\\' . $className;

        $reason = ClassLoadFailures::reasonFor($fullyQualifiedClassName);
        if ($reason !== null) {
            return $this->report(
                $realPath,
                $fullyQualifiedClassName,
                ClassLoadFailures::isSyntaxError($fullyQualifiedClassName) ? UndiscoveredFacadeProblem::SyntaxError : UndiscoveredFacadeProblem::Failed,
                $reason,
            );
        }

        if (!ScannedClass::canBeLoaded($fullyQualifiedClassName, $realPath)) {
            return $this->report(
                $realPath,
                $fullyQualifiedClassName,
                UndiscoveredFacadeProblem::DeclaresOthers,
                self::DECLARES_OTHER_CLASSES,
            );
        }

        try {
            return $this->inspectClass($realPath, $fullyQualifiedClassName);
        } catch (Throwable $throwable) {
            ClassLoadFailures::capture($fullyQualifiedClassName, $throwable, $realPath);
            return $this->report(
                $realPath,
                $fullyQualifiedClassName,
                $throwable instanceof ParseError ? UndiscoveredFacadeProblem::SyntaxError : UndiscoveredFacadeProblem::Failed,
                ClassLoadFailures::describe($throwable),
            );
        }
    }

    private function inspectClass(string $realPath, string $fullyQualifiedClassName): ?UndiscoveredFacadeFile
    {
        if (!class_exists($fullyQualifiedClassName)) {
            // An interface, trait or enum named like a Facade is loadable and
            // simply not a module. Reporting it would be reporting a decision.
            // Without the autoloader: class_exists() made it run the file, and a
            // second run of a file with another class ends the process.
            if (interface_exists($fullyQualifiedClassName, false)
                || trait_exists($fullyQualifiedClassName, false)
                || enum_exists($fullyQualifiedClassName, false)
            ) {
                return null;
            }

            return ScannedClass::canBeLoaded($fullyQualifiedClassName, $realPath)
                ? $this->report($realPath, $fullyQualifiedClassName, UndiscoveredFacadeProblem::NotLoadable)
                : $this->report($realPath, $fullyQualifiedClassName, UndiscoveredFacadeProblem::DeclaresOthers, self::DECLARES_OTHER_CLASSES);
        }

        if ((new ReflectionClass($fullyQualifiedClassName))->isSubclassOf(AbstractFacade::class)) {
            return null;
        }

        // AbstractFacade itself, and any project base facade sitting between it
        // and the real ones, are named like facades and are not modules.
        if ($fullyQualifiedClassName === AbstractFacade::class
            || (new ReflectionClass($fullyQualifiedClassName))->isAbstract()
        ) {
            return null;
        }

        return $this->report(
            $realPath,
            $fullyQualifiedClassName,
            UndiscoveredFacadeProblem::NotAFacade,
        );
    }

    private function report(string $path, string $className, UndiscoveredFacadeProblem $problem, string $reason = ''): UndiscoveredFacadeFile
    {
        return new UndiscoveredFacadeFile($path, $className, $problem, $reason, $this->isInTests($className));
    }

    /**
     * The default scan covers the whole project, and a test may keep a broken
     * file on purpose. Tests that share the namespace of the code do not make
     * the code a test.
     */
    private function isInTests(string $className): bool
    {
        if (TestNamespace::contains($className)) {
            return true;
        }

        return $this->longestMatch($className, $this->devPrefixes) > $this->longestMatch($className, $this->prefixes);
    }

    /**
     * @param list<string> $prefixes
     */
    private function longestMatch(string $className, array $prefixes): int
    {
        $longest = 0;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($className, $prefix)) {
                $longest = max($longest, strlen($prefix));
            }
        }

        return $longest;
    }

    /**
     * Named the way the scaffolder names a module's Facade, and only that:
     * `Blog/BlogFacade.php`, or `Blog/Facade.php` for a `--short-name` module.
     *
     * Ending in the suffix is not enough. `Facade` is an ordinary word -- this
     * finder's own `UndiscoveredFacadeFile` ends in it, and so will a project's
     * `NullFacade` or `FacadeRegistry` -- and reporting those would bury the one
     * case worth reading under the ones that were never modules. A class named
     * after its own directory is a module or a mistake, and both are worth
     * saying.
     */
    private function looksLikeModuleFacade(string $className, string $realPath): bool
    {
        $moduleName = basename(dirname($realPath));

        foreach ($this->facadeSuffixes as $suffix) {
            if ($suffix === '') {
                continue;
            }

            if ($className === $suffix || $className === $moduleName . $suffix) {
                return true;
            }
        }

        return false;
    }

    private function classNameOf(SplFileInfo $fileInfo): string
    {
        $filename = $fileInfo->getFilename();
        $dotPos = strpos($filename, '.');

        return $dotPos !== false ? substr($filename, 0, $dotPos) : $filename;
    }

    private function namespaceOf(string $realPath): string
    {
        $fileContent = file_get_contents($realPath);
        if ($fileContent === false) {
            return '';
        }

        return DeclaredNamespace::of($fileContent);
    }
}
