<?php

declare(strict_types=1);

namespace Gacela\Framework\Container;

use Gacela\Container\PlanCache;
use Throwable;

use function register_shutdown_function;

/**
 * One constructor-plan cache for every container Gacela builds.
 *
 * A module container inherits the plans of its parent. This covers the
 * containers that have no common parent, such as those of
 * {@see \Gacela\Framework\ClassResolver\AbstractClassResolver} and
 * {@see Locator}, which would each reflect the same classes.
 *
 * Only reflection output is shared. Bindings, tags and instances stay private
 * to each container.
 *
 * @internal
 */
final class SharedPlanCache
{
    public const FILENAME = 'gacela-container-plans.php';

    private static ?PlanCache $instance = null;

    private static ?string $file = null;

    private static int $countOnDisk = 0;

    private static bool $writeRegistered = false;

    public static function getInstance(): PlanCache
    {
        return self::$instance ??= new PlanCache();
    }

    /**
     * Start this process from the plans saved in $file, and save them back when it
     * ends if it planned anything new. Under PHP-FPM every request would otherwise
     * reflect the same classes again.
     *
     * Entries whose class file changed are dropped when read, so a deploy that
     * forgets cache:clear is safe.
     */
    public static function persistIn(string $file): void
    {
        // A process that already planned (a worker re-bootstrapping) keeps what
        // it has: it is at least as current as the file.
        if (!self::$instance instanceof PlanCache) {
            self::$instance = PlanCache::fromFile($file);
            self::$countOnDisk = self::$instance->count();
        } elseif (self::$file !== $file) {
            self::$countOnDisk = 0;
        }

        self::$file = $file;

        if (!self::$writeRegistered) {
            self::$writeRegistered = true;
            register_shutdown_function(self::writeIfGrown(...));
        }
    }

    /**
     * @internal called at shutdown; public so a long-running process can save
     *   between jobs
     */
    public static function writeIfGrown(): void
    {
        if (self::$file === null || !self::$instance instanceof PlanCache || self::$instance->count() <= self::$countOnDisk) {
            return;
        }

        try {
            self::$instance->writeTo(self::$file);
            self::$countOnDisk = self::$instance->count();
        } catch (Throwable) {
            // Plans only save reflection. A cache directory that went away
            // or turned read-only costs the next request that, nothing more.
        }
    }

    /**
     * Frees memory only: a plan is keyed on a class name, so it cannot go stale
     * within a process.
     */
    public static function resetCache(): void
    {
        self::$instance = null;
        self::$file = null;
        self::$countOnDisk = 0;
    }
}
