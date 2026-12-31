<?php

declare(strict_types=1);

namespace Gacela\Console\Application\CacheWarm;

use Exception;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\AllAppModules\TestNamespace;
use Gacela\Framework\ClassResolver\AbstractClassResolver;
use Gacela\Framework\ClassResolver\Config\ConfigResolver;
use Gacela\Framework\ClassResolver\Factory\FactoryResolver;
use Gacela\Framework\ClassResolver\Provider\ProviderResolver;
use Gacela\Framework\ServiceResolver\DocBlockResolver;
use Gacela\Framework\ServiceResolver\ReflectionClassPool;
use Gacela\Framework\ServiceResolver\ServiceMapAccessors;

use function array_filter;
use function array_values;
use function class_exists;

final class CacheWarmService
{
    /** @var list<AbstractClassResolver>|null */
    private ?array $classResolvers = null;

    /**
     * Resolve a module's Factory, Config, and Provider, so the class-name cache is
     * filled before the first request.
     *
     * @param class-string $facadeClass
     */
    public function warmClassResolution(string $facadeClass): void
    {
        if (!class_exists($facadeClass)) {
            return;
        }

        foreach ($this->classResolvers() as $resolver) {
            try {
                $resolver->resolve($facadeClass);
            } catch (Exception) {
                // The class name is cached before the pillar is built, and its
                // dependencies may not be constructible during warm; skip.
            }
        }
    }

    /**
     * @param list<AppModule> $modules
     *
     * @return list<AppModule>
     */
    public function filterProductionModules(array $modules): array
    {
        return array_values(array_filter(
            $modules,
            static fn (AppModule $module): bool => !TestNamespace::contains($module->facadeClass()),
        ));
    }

    /**
     * @return list<array{type: string, className: class-string}>
     */
    public function getModuleClasses(AppModule $module): array
    {
        $classes = [
            ['type' => 'Facade', 'className' => $module->facadeClass()],
        ];

        if ($module->factoryClass() !== null) {
            $classes[] = ['type' => 'Factory', 'className' => $module->factoryClass()];
        }

        if ($module->configClass() !== null) {
            $classes[] = ['type' => 'Config', 'className' => $module->configClass()];
        }

        if ($module->providerClass() !== null) {
            $classes[] = ['type' => 'Provider', 'className' => $module->providerClass()];
        }

        return $classes;
    }

    /**
     * class_exists() autoloads by default, so the guard below is what actually
     * loads the class; a second autoloading call would be a no-op.
     */
    public function resolveClass(string $className): void
    {
        if (!class_exists($className)) {
            throw new ClassNotFoundException($className);
        }
    }

    /**
     * Pre-resolve the pillar accessors this class declares with `#[ServiceMap]`.
     *
     * An accessor the class really declares as a method is skipped: the entries are
     * only read from `ServiceResolverAwareTrait::__call()`, which PHP does not call
     * for an existing method.
     *
     * @param class-string $className
     */
    public function warmAttributeCache(string $className): void
    {
        if (!class_exists($className)) {
            return;
        }

        try {
            $reflectionClass = ReflectionClassPool::get($className);
            $docBlockResolver = DocBlockResolver::fromClassName($className);

            foreach (array_keys(ServiceMapAccessors::declaredOn($reflectionClass)) as $methodName) {
                if ($reflectionClass->hasMethod($methodName)) {
                    continue;
                }

                // Called for its side effect: resolving populates the attribute cache.
                $docBlockResolver->getDocBlockResolvable($methodName);
            }
        } catch (Exception) {
            // User code may not be constructible while warming. An Error is a
            // programming bug and is not caught.
        }
    }

    /**
     * @return list<AbstractClassResolver>
     */
    private function classResolvers(): array
    {
        return $this->classResolvers ??= [
            new FactoryResolver(),
            new ConfigResolver(),
            new ProviderResolver(),
        ];
    }
}
