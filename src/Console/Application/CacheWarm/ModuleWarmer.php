<?php

declare(strict_types=1);

namespace Gacela\Console\Application\CacheWarm;

use Gacela\Console\Domain\AllAppModules\AppModule;
use Throwable;

/**
 * Warms the cache for one module at a time and reports progress through the
 * output formatter.
 *
 * Skipped and failed are counted apart: a missing pillar class is normal, one
 * whose autoloading throws is not.
 *
 * @psalm-type WarmStats = array{int, int, int}
 */
final class ModuleWarmer
{
    public function __construct(
        private readonly CacheWarmService $cacheWarmService,
        private readonly CacheWarmOutputFormatter $formatter,
    ) {
    }

    /**
     * Warm modules sequentially.
     *
     * @param list<AppModule> $modules
     *
     * @return WarmStats [resolvedCount, skippedCount, failedCount]
     */
    public function warmModules(array $modules, bool $warmAttributes): array
    {
        $resolvedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        foreach ($modules as $module) {
            [$resolved, $skipped, $failed] = $this->warmModule($module, $warmAttributes);
            $resolvedCount += $resolved;
            $skippedCount += $skipped;
            $failedCount += $failed;
        }

        return [$resolvedCount, $skippedCount, $failedCount];
    }

    /**
     * Warm a single module's cache.
     *
     * @return WarmStats [resolvedCount, skippedCount, failedCount]
     */
    public function warmModule(AppModule $module, bool $warmAttributes): array
    {
        $resolvedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        $this->formatter->writeModuleName($module->moduleName());

        $moduleClasses = $this->cacheWarmService->getModuleClasses($module);

        foreach ($moduleClasses as $classInfo) {
            try {
                $this->cacheWarmService->resolveClass($classInfo['className']);

                $problem = $warmAttributes
                    ? $this->cacheWarmService->warmAttributeCache($classInfo['className'])
                    : null;

                $this->formatter->writeClassResolved($classInfo['type'], $classInfo['className']);
                if ($problem !== null) {
                    $this->formatter->writeAccessorsNotCached($classInfo['type'], $problem);
                }

                ++$resolvedCount;
            } catch (ClassNotFoundException) {
                $this->formatter->writeClassSkipped($classInfo['type'], $classInfo['className']);
                ++$skippedCount;
            } catch (Throwable $e) {
                $this->formatter->writeClassFailed($classInfo['type'], $classInfo['className'], $e->getMessage());
                ++$failedCount;
            }
        }

        try {
            foreach ($this->cacheWarmService->warmClassResolution($module->facadeClass()) as $kind => $problem) {
                $this->formatter->writePillarNotBuilt($kind, $problem);
            }
        } catch (Throwable $throwable) {
            // A module that cannot be resolved during warm (even via a PHP Error) must be
            // reported and counted as failed, not abort warming for every remaining module.
            $this->formatter->writeClassFailed('Facade', $module->facadeClass(), $throwable->getMessage());
            ++$failedCount;
        }

        $this->formatter->writeEmptyLine();

        return [$resolvedCount, $skippedCount, $failedCount];
    }
}
