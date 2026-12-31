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
    /** @var array<string, AbstractClassResolver>|null */
    private ?array $classResolvers = null;

    /**
     * Resolve a module's Factory, Config, and Provider, so the class-name cache is
     * filled before the first request.
     *
     * @param class-string $facadeClass
     *
     * @return array<string, string> why a pillar could not be built, by its kind
     */
    public function warmClassResolution(string $facadeClass): array
    {
        if (!class_exists($facadeClass)) {
            return [];
        }

        $problems = [];
        foreach ($this->classResolvers() as $kind => $resolver) {
            try {
                $resolver->resolve($facadeClass);
            } catch (Exception $exception) {
                // Not a failure: the class name is cached before the pillar is built,
                // and its dependencies may not be constructible during warm.
                $problems[$kind] = $exception->getMessage();
            }
        }

        return $problems;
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
     *
     * @return ?string why the accessors could not all be cached
     */
    public function warmAttributeCache(string $className): ?string
    {
        if (!class_exists($className)) {
            return null;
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
        } catch (Exception $exception) {
            // User code may not be constructible while warming. An Error is a
            // programming bug and is not caught.
            return $exception->getMessage();
        }

        return null;
    }

    /**
     * @return array<string, AbstractClassResolver>
     */
    private function classResolvers(): array
    {
        return $this->classResolvers ??= [
            FactoryResolver::TYPE => new FactoryResolver(),
            ConfigResolver::TYPE => new ConfigResolver(),
            ProviderResolver::TYPE => new ProviderResolver(),
        ];
    }
}
