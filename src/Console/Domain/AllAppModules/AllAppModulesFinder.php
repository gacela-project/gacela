<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use Gacela\Console\Domain\ClassLoading\ClassLoadFailures;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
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
     * The class this file declares, when it is a Facade -- and nothing more.
     *
     * The module used to be built first and the Facade question asked of it
     * afterwards, so every class in the project got an `AppModule`: three class
     * resolvers run for a Factory, a Config and a Provider, each one resolving
     * to an *instance*, and the whole thing discarded for the ~90% of classes
     * that are not Facades at all. Asking first costs a `ReflectionClass` and
     * answers for the same set.
     *
     * @return ?class-string
     */
    private function findFacadeClass(SplFileInfo $fileInfo, string $filter): ?string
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

        $fileContent = file_get_contents($realPath);
        if ($fileContent === false) {
            return null;
        }

        if (!$this->declaresSomethingThatExtends($fileContent)) {
            return null;
        }

        $namespace = $this->getNamespace($fileContent);
        $className = $this->buildClassName($fileInfo);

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
     * Whether the file declares a class that extends anything at all.
     *
     * A Facade is accepted by descent from `AbstractFacade`, so a file where
     * no class extends anything cannot hold one -- and `class_exists()` on it
     * costs the autoloader a compile of a class this finder will reject. That
     * is most of the project: 454 of 1627 classes here.
     *
     * Loose on purpose, and matched anywhere rather than anchored to the start
     * of a line. The two directions are not symmetric: a false positive costs
     * one load, and a false negative loses a module silently -- the fault this
     * finder's own history is full of. So the pattern is written to over-match.
     * Text inside a comment or a heredoc counts, an attribute or a modifier
     * before `class` does not hide it, and `class Foo\n    extends Bar` is
     * matched because `\s+` spans newlines. So is a comment between the words,
     * whatever it holds, a name with letters outside ASCII, and a keyword in
     * capitals.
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

    private function buildClassName(SplFileInfo $fileInfo): string
    {
        $pieces = explode(DIRECTORY_SEPARATOR, $fileInfo->getFilename());
        $filename = end($pieces);

        $dotPos = strpos($filename, '.');

        return $dotPos !== false ? substr($filename, 0, $dotPos) : $filename;
    }

    /**
     * Any descendant counts, not only a direct child. A project that puts its
     * own base facade in between -- `RealFacade extends ProjectBaseFacade
     * extends AbstractFacade` -- is a normal shape, and comparing the immediate
     * parent by name dropped every one of those modules from list, doctor,
     * graph and cache-warm without saying so.
     *
     * isSubclassOf() is false for AbstractFacade itself, which is what we want:
     * the base class is not a module.
     *
     * @param class-string $className
     */
    private function isFacade(string $className): bool
    {
        return (new ReflectionClass($className))
            ->isSubclassOf(AbstractFacade::class);
    }
}
