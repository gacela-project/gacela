<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use Gacela\Console\Domain\ClassLoading\ClassLoadFailures;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Console\Domain\ClassLoading\ScannedFile;
use Gacela\Framework\AbstractFacade;
use Gacela\Framework\ClassResolver\ClassNameFinder\ClassValidator;
use OuterIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

use function sprintf;

final class AllAppModulesFinder
{
    /**
     * @param OuterIterator<array-key, SplFileInfo> $fileIterator
     */
    public function __construct(
        private readonly OuterIterator $fileIterator,
        private readonly AppModuleCreator $appModuleCreator,
        private readonly FacadeAncestry $facadeAncestry = new FacadeAncestry(),
    ) {
    }

    /**
     * @return list<AppModule>
     */
    public function findAllAppModules(string $filter): array
    {
        $result = [];

        /** @var SplFileInfo $fileInfo */
        foreach ($this->fileIterator as $fileInfo) {
            $facadeClass = $this->findFacadeClass($fileInfo, $filter);
            if ($facadeClass === null) {
                continue;
            }

            $result[$facadeClass] = $this->appModuleCreator->fromClass($facadeClass);
        }

        uksort($result, static fn ($a, $b): int => $a <=> $b);

        return array_values($result);
    }

    /**
     * The class this file declares, when it is a Facade. Checked before the module is
     * built, because that resolves an instance of every pillar.
     *
     * @return ?class-string
     */
    private function findFacadeClass(SplFileInfo $fileInfo, string $filter): ?string
    {
        $realPath = ScannedFile::pathOf($fileInfo);
        if ($realPath === null) {
            return null;
        }

        $fileContent = file_get_contents($realPath);
        if ($fileContent === false) {
            return null;
        }

        if (!$this->declaresSomethingThatExtends($fileContent)) {
            return null;
        }

        $namespace = $this->getNamespace($fileContent);
        $className = ScannedFile::classNameOf($fileInfo);

        if ($className === '' || $namespace === '') {
            return null;
        }

        $fullyQualifiedClassName = sprintf(
            '%s\\%s',
            $namespace,
            $className,
        );

        if ($filter !== '') {
            $filterNamespace = str_replace('/', '\\', $filter);
            if (!str_contains($fullyQualifiedClassName, $filterNamespace)) {
                return null;
            }
        }

        if (ClassLoadFailures::reasonFor($fullyQualifiedClassName) !== null
            || $this->facadeAncestry->rulesOut($fullyQualifiedClassName, $realPath, $fileContent)
        ) {
            return null;
        }

        // Which of the two comes first depends on the disk: this search, or the
        // resolver asking for the pillars of a module. It asks again after a reset.
        if (!ScannedClass::canBeLoaded($fullyQualifiedClassName, $realPath)) {
            if (ScannedClass::wouldRunAgain($fullyQualifiedClassName)) {
                ClassValidator::rememberFileWithoutClass($fullyQualifiedClassName);
            }

            return null;
        }

        try {
            if (!class_exists($fullyQualifiedClassName)) {
                if (!ScannedClass::canBeLoaded($fullyQualifiedClassName, $realPath)) {
                    ClassValidator::rememberFileWithoutClass($fullyQualifiedClassName);
                }

                return null;
            }
        } catch (Throwable $throwable) {
            ClassLoadFailures::capture($fullyQualifiedClassName, $throwable, $realPath);
            return null;
        }

        if (!$this->isFacade($fullyQualifiedClassName)) {
            return null;
        }

        return $fullyQualifiedClassName;
    }

    /**
     * Whether the file declares a class that extends anything at all. If not, it
     * cannot hold a Facade, and loading its class is not needed.
     *
     * The pattern matches too much on purpose, comments and heredocs included: a
     * wrong match costs one load, a missed one loses a module silently.
     */
    private function declaresSomethingThatExtends(string $fileContent): bool
    {
        $gap = '(?:\s|/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*)+';

        return preg_match('~\bclass' . $gap . '[\w\x80-\xff]+' . $gap . 'extends\b~is', $fileContent) === 1;
    }

    private function getNamespace(string $fileContent): string
    {
        return DeclaredNamespace::of($fileContent);
    }

    /**
     * Any descendant counts, because a project may put its own base facade in
     * between. isSubclassOf() is false for AbstractFacade itself, which is not a
     * module.
     *
     * @param class-string $className
     */
    private function isFacade(string $className): bool
    {
        return (new ReflectionClass($className))
            ->isSubclassOf(AbstractFacade::class);
    }
}
