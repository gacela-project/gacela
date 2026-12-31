<?php

declare(strict_types=1);

namespace Gacela\Framework\Cache;

/**
 * Snapshot of a {@see FileCache} directory: entry count, total size in bytes and
 * the oldest and newest mtime. Hits and misses are not tracked, to keep the
 * cache cheap.
 */
final class FileCacheStats
{
    public function __construct(
        public readonly int $entries,
        public readonly int $bytes,
        public readonly ?int $oldestAt,
        public readonly ?int $newestAt,
    ) {
    }
}
