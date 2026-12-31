<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Bootstrap;

use Gacela\Framework\Event\GacelaEventInterface;

use function sprintf;

/**
 * An installed package's declared Gacela config was read and merged.
 *
 * One per package, in merge order, dispatched after the whole configuration is
 * assembled, so that a listener in `gacela.php` receives it. `configFile()` is
 * the absolute path of the file that ran.
 */
final class PackageConfigMergedEvent implements GacelaEventInterface
{
    public function __construct(
        private readonly string $packageName,
        private readonly string $configFile,
        private readonly int $position,
    ) {
    }

    public function packageName(): string
    {
        return $this->packageName;
    }

    public function configFile(): string
    {
        return $this->configFile;
    }

    /**
     * 1-based place in the merge order.
     */
    public function position(): int
    {
        return $this->position;
    }

    public function toString(): string
    {
        return sprintf(
            '%s {packageName:"%s", configFile:"%s", position:%d}',
            self::class,
            $this->packageName,
            $this->configFile,
            $this->position,
        );
    }
}
