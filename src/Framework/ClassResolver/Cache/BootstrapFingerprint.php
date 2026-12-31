<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\Cache;

use function ksort;
use function serialize;
use function sha1;
use function substr;

/**
 * The part of a bootstrap that decides what a class-name cache key resolves to,
 * as a hash for a filename: the project namespaces, whose order is significant,
 * and the suffix types, which are sorted because theirs is not.
 */
final class BootstrapFingerprint
{
    /**
     * @param list<string> $projectNamespaces
     * @param array<string, list<string>|string> $suffixTypes
     */
    public static function compute(array $projectNamespaces, array $suffixTypes): string
    {
        ksort($suffixTypes);

        return substr(sha1(serialize([$projectNamespaces, $suffixTypes])), 0, 12);
    }
}
