<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ClassLoading;

use function class_exists;
use function enum_exists;
use function get_included_files;
use function in_array;
use function interface_exists;
use function trait_exists;

/**
 * A class named after the file a scan found it in.
 */
final class ScannedClass
{
    /**
     * Whether asking the autoloader for the class can only answer, never crash.
     *
     * A file with several classes, loaded through a classmap or by hand, may
     * have run without declaring the one it is named after. The autoloader
     * would run it again, and PHP cannot recover from "Cannot redeclare class".
     */
    public static function canBeLoaded(string $className, string $realPath): bool
    {
        return class_exists($className, false)
            || interface_exists($className, false)
            || trait_exists($className, false)
            || enum_exists($className, false)
            || !in_array($realPath, get_included_files(), true);
    }
}
