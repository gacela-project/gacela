<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Cache;

use Gacela\Framework\Event\GacelaEventInterface;

use function sprintf;

/**
 * Skipped and failed are separate counts: a module without some pillar is
 * normal, and must not alert a listener that checks `failedCount() > 0`.
 */
final class CacheWarmedEvent implements GacelaEventInterface
{
    public function __construct(
        private readonly int $moduleCount,
        private readonly int $failedCount,
        private readonly int $skippedCount = 0,
    ) {
    }

    public function moduleCount(): int
    {
        return $this->moduleCount;
    }

    /**
     * Pillars that were found and failed to resolve. This is the count to alert on.
     */
    public function failedCount(): int
    {
        return $this->failedCount;
    }

    /**
     * Pillars a module declares but does not have. Healthy, and not an error.
     */
    public function skippedCount(): int
    {
        return $this->skippedCount;
    }

    public function toString(): string
    {
        return sprintf(
            '%s {moduleCount:%d, failedCount:%d, skippedCount:%d}',
            self::class,
            $this->moduleCount,
            $this->failedCount,
            $this->skippedCount,
        );
    }
}
