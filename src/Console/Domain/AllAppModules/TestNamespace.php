<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use function ltrim;
use function str_contains;

/**
 * Tells the modules of an application from the ones its tests bring along,
 * which the default scan of the whole project finds too.
 */
final class TestNamespace
{
    private const SEGMENTS = ['\\Test\\', '\\Tests\\', '\\Fixtures\\', '\\Benchmark\\'];

    /**
     * Whole namespace segments, the first one included: a 'Test' substring would also
     * match modules such as App\Testimonial\TestimonialFacade.
     */
    public static function contains(string $className): bool
    {
        $className = '\\' . ltrim($className, '\\');

        foreach (self::SEGMENTS as $segment) {
            if (str_contains($className, $segment)) {
                return true;
            }
        }

        return false;
    }
}
