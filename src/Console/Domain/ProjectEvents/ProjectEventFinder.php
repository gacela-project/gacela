<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ProjectEvents;

use Gacela\Console\Domain\AllAppModules\DeclaredNamespace;
use Gacela\Console\Domain\ClassLoading\ClassLoadFailures;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Console\Domain\ClassLoading\ScannedFile;
use Gacela\Framework\Event\GacelaEventInterface;
use OuterIterator;
use SplFileInfo;
use Throwable;

use function file_get_contents;
use function is_a;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

/**
 * The events an application declares, for `debug:events` and `doctor`. It walks
 * the same directories as module discovery.
 *
 * Every `.php` file is read, but a class is only loaded when the file names
 * `GacelaEventInterface` or is called `*Event.php`, because loading every class
 * is slow.
 *
 * An event with neither is missed, such as `InvoiceIssued extends DomainEvent`,
 * where only the parent names the interface.
 */
final class ProjectEventFinder
{
    private const string EVENT_FILE_SUFFIX = 'Event.php';

    /**
     * The framework's own events come from the installed package. Finding them here
     * too would list them twice when the scan path includes Gacela's source.
     */
    private const string FRAMEWORK_EVENT_NAMESPACE = 'Gacela\\Framework\\Event\\';

    /**
     * @param OuterIterator<array-key, SplFileInfo> $fileIterator
     * @param list<string> $projectNamespaces the `setProjectNamespaces()` list, when the
     *   application declared one: a class outside it is not the project's event
     */
    public function __construct(
        private readonly OuterIterator $fileIterator,
        private readonly array $projectNamespaces = [],
    ) {
    }

    /**
     * @return list<class-string>
     */
    public function find(): array
    {
        $classes = [];

        /** @var SplFileInfo $fileInfo */
        foreach ($this->fileIterator as $fileInfo) {
            $class = $this->eventClassIn($fileInfo);

            if ($class !== null) {
                // Keyed by the class name, because overlapping paths reach a file
                // twice.
                $classes[$class] = $class;
            }
        }

        // Sorted, because the filesystem gives the directories in any order.
        // `sort()` also drops the keys.
        sort($classes);

        /** @var list<class-string> $classes */
        return $classes;
    }

    /**
     * @return class-string|null
     */
    private function eventClassIn(SplFileInfo $fileInfo): ?string
    {
        $realPath = ScannedFile::pathOf($fileInfo);
        if ($realPath === null) {
            return null;
        }

        $fileContent = file_get_contents($realPath);

        if ($fileContent === false) {
            return null;
        }

        if (!$this->looksLikeAnEvent($fileInfo, $fileContent)) {
            return null;
        }

        $namespace = $this->namespaceOf($fileContent);

        if ($namespace === '' || !$this->isProjectNamespace($namespace)) {
            return null;
        }

        /** @var class-string $class */
        $class = $namespace . '\\' . ScannedFile::classNameOf($fileInfo);

        if (ClassLoadFailures::reasonFor($class) !== null || !ScannedClass::canBeLoaded($class, $realPath)) {
            return null;
        }

        // A file can name the interface for other reasons, such as a type-hint, so
        // the class itself decides.
        try {
            return is_a($class, GacelaEventInterface::class, true) ? $class : null;
        } catch (Throwable $throwable) {
            ClassLoadFailures::capture($class, $throwable, $realPath);
            return null;
        }
    }

    private function looksLikeAnEvent(SplFileInfo $fileInfo, string $fileContent): bool
    {
        return str_ends_with($fileInfo->getFilename(), self::EVENT_FILE_SUFFIX)
            || str_contains($fileContent, 'GacelaEventInterface');
    }

    /**
     * A declared project namespace decides when there is one. Otherwise everything
     * outside the framework's event namespace counts.
     */
    private function isProjectNamespace(string $namespace): bool
    {
        if (str_starts_with($namespace . '\\', self::FRAMEWORK_EVENT_NAMESPACE)) {
            return false;
        }

        if ($this->projectNamespaces === []) {
            return true;
        }

        foreach ($this->projectNamespaces as $projectNamespace) {
            if (str_starts_with($namespace . '\\', $projectNamespace . '\\')) {
                return true;
            }
        }

        return false;
    }

    private function namespaceOf(string $fileContent): string
    {
        return DeclaredNamespace::of($fileContent);
    }
}
