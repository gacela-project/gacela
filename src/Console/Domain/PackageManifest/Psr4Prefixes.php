<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\PackageManifest;

use function str_starts_with;
use function strlen;

/**
 * How composer picks the psr-4 prefix that owns a class name: the longest match
 * wins, so `Gacela\LaravelBridge\` goes before `Gacela\`.
 */
final class Psr4Prefixes
{
    /**
     * The longest declared prefix this class name starts with, or null when nothing
     * claims it.
     *
     * @param array<string, mixed> $byPrefix
     */
    public static function longestMatching(array $byPrefix, string $className): ?string
    {
        $best = null;

        foreach ($byPrefix as $prefix => $_value) {
            if (!str_starts_with($className, $prefix)) {
                continue;
            }

            if ($best === null || strlen($prefix) > strlen($best)) {
                $best = $prefix;
            }
        }

        return $best;
    }
}
