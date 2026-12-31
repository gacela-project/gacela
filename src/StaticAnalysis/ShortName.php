<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use function strrpos;
use function substr;

/**
 * The last segment of a fully qualified name. The pillar rules match a suffix against
 * it, so that a namespace segment does not count.
 */
final class ShortName
{
    public static function of(string $className): string
    {
        $pos = strrpos($className, '\\');

        return $pos === false ? $className : substr($className, $pos + 1);
    }
}
