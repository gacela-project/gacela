<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\PublicApi;

use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\StaticAnalysis\ModuleBoundary;
use Gacela\StaticAnalysis\PublicApiSurface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

use function dirname;
use function is_string;
use function sort;
use function str_replace;
use function strlen;
use function strrpos;
use function substr;

/**
 * Lists what a module exports. The same {@see ModuleBoundary} the analysers use
 * decides, so this and PHPStan and Psalm agree.
 */
final class ModulePublicApiScanner
{
    /**
     * @param list<string> $publicApiSegments sub-namespace names a module publishes
     */
    public function __construct(
        private readonly array $publicApiSegments = PublicApiSurface::DEFAULT_SEGMENTS,
    ) {
    }

    /**
     * Every class the module publishes, sorted so that two runs can be compared.
     *
     * @return list<string>
     */
    public function scan(AppModule $module): array
    {
        $moduleNamespace = $module->fullModuleName();
        $rootNamespace = $this->parentNamespaceOf($moduleNamespace);
        $directory = $this->directoryOf($module);

        // A module directly in the root namespace has no namespace above it, which
        // the boundary cannot describe. It does not happen for a resolved facade.
        if ($rootNamespace === null || $directory === null) {
            return [];
        }

        $boundary = new ModuleBoundary($rootNamespace, 1, [], $this->publicApiSegments);

        $published = [];
        foreach ($this->classesIn($directory, $moduleNamespace) as $class) {
            if ($boundary->isPublicApi($class)) {
                $published[] = $class;
            }
        }

        sort($published);

        return $published;
    }

    /**
     * The class name each php file under the module would have, psr-4 style. A file
     * without that class is not published, because the boundary answers false for
     * what it cannot load.
     *
     * @return iterable<string>
     */
    private function classesIn(string $directory, string $namespace): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }

            if ($fileInfo->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($fileInfo->getPathname(), strlen($directory) + 1, -strlen('.php'));
            $class = $namespace . '\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

            if (ScannedClass::canBeLoaded($class, (string) $fileInfo->getRealPath())) {
                yield $class;
            }
        }
    }

    private function directoryOf(AppModule $module): ?string
    {
        $facadeFile = (new ReflectionClass($module->facadeClass()))->getFileName();

        return is_string($facadeFile) ? dirname($facadeFile) : null;
    }

    private function parentNamespaceOf(string $namespace): ?string
    {
        $position = strrpos($namespace, '\\');

        return $position === false ? null : substr($namespace, 0, $position);
    }
}
