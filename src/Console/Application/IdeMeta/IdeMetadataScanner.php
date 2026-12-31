<?php

declare(strict_types=1);

namespace Gacela\Console\Application\IdeMeta;

use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Console\Domain\IdeMeta\ProvidedDependencyMap;
use Gacela\Framework\Attribute\ProvidesScanner;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

use function count;

/**
 * Reads the type of every string-keyed service an application provides, through
 * reflection, so no Provider is instantiated.
 */
final class IdeMetadataScanner
{
    /**
     * @param list<AppModule> $modules
     */
    public function scan(array $modules): ProvidedDependencyMap
    {
        // Keyed by class name as well as held as the value, so that repeated
        // claims of one type collapse to one entry without counting.
        /** @var array<string, array<class-string, class-string>> $claims */
        $claims = [];

        foreach ($modules as $module) {
            $providerClass = $module->providerClass();

            // A module without a Provider contributes nothing, and the modules
            // after it still do.
            if ($providerClass === null) {
                continue;
            }

            foreach ($this->providedTypes($providerClass) as $id => $className) {
                $claims[$id][$className] = $className;
            }
        }

        $entries = [];
        $ambiguous = [];

        foreach ($claims as $id => $classNames) {
            $candidates = array_values($classNames);

            // Two providers agreeing on the type is not a conflict, however many
            // register the id; only disagreement leaves nothing to write.
            if (count($candidates) === 1) {
                $entries[$id] = $candidates[0];
                continue;
            }

            sort($candidates);
            $ambiguous[$id] = $candidates;
        }

        return new ProvidedDependencyMap($entries, $ambiguous);
    }

    /**
     * @param class-string $providerClass
     *
     * @return array<string, class-string>
     */
    private function providedTypes(string $providerClass): array
    {
        $types = [];

        foreach (ProvidesScanner::entriesFor(new ReflectionClass($providerClass)) as $entry) {
            $id = $entry['id'];
            // The wildcard the renderer always writes already covers an id that names
            // a class. The return type would replace the contract with today's
            // implementation.
            if (ScannedClass::exists($id)) {
                continue;
            }

            $className = $this->returnedClass($entry['method']);

            if ($className !== null) {
                $types[$id] = $className;
            }
        }

        return $types;
    }

    /**
     * The class a `#[Provides]` method declares it returns, when the editor map can
     * express it. `array`, unions and `?Foo` are skipped: writing `Foo` for `?Foo`
     * would hide the null the caller has to handle.
     *
     * @return class-string|null
     */
    private function returnedClass(ReflectionMethod $method): ?string
    {
        $returnType = $method->getReturnType();

        if (!$returnType instanceof ReflectionNamedType || $returnType->isBuiltin() || $returnType->allowsNull()) {
            return null;
        }

        $name = $this->resolveRelativeType($returnType->getName(), $method->getDeclaringClass());

        return ScannedClass::exists($name) ? $name : null;
    }

    /**
     * `self`, `static` and `parent` named as the class each stands for.
     *
     * PHP 8.5 resolves `self` and `parent` in `getName()` and earlier versions do
     * not, so without this the generated file, whose content `doctor` compares, would
     * depend on the PHP version. `static` becomes the declaring class.
     *
     * Lower-cased because 8.4 returns the casing the source used, such as `SELF`.
     *
     * @param ReflectionClass<object> $declaringClass
     */
    private function resolveRelativeType(string $name, ReflectionClass $declaringClass): string
    {
        $parent = $declaringClass->getParentClass();

        return match (strtolower($name)) {
            'self', 'static' => $declaringClass->getName(),
            // A class declaring `: parent` always has one; falling back to the
            // literal keeps this total, and it resolves to no class anyway.
            'parent' => $parent === false ? $name : $parent->getName(),
            default => $name,
        };
    }
}
