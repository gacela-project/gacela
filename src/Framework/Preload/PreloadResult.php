<?php

declare(strict_types=1);

namespace Gacela\Framework\Preload;

use function count;
use function implode;
use function sprintf;

/**
 * What a preload run loaded, and what it could not. The names are kept, because
 * a skipped class is missing from the image without any other sign.
 */
final class PreloadResult
{
    /**
     * @param list<class-string> $linked
     * @param list<string> $skipped
     */
    public function __construct(
        private readonly array $linked,
        private readonly array $skipped,
    ) {
    }

    public function linkedCount(): int
    {
        return count($this->linked);
    }

    /**
     * @return list<string>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * The line an operator reads at startup, naming the skipped classes.
     */
    public function summary(): string
    {
        $summary = sprintf(
            'Gacela Opcache Preload: %d classes linked, %d skipped',
            count($this->linked),
            count($this->skipped),
        );

        if ($this->skipped === []) {
            return $summary;
        }

        return $summary . ' (' . implode(', ', $this->skipped) . ')';
    }
}
