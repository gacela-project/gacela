<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ClassLoading;

use ReflectionClass;
use ReflectionFunction;

use function array_slice;
use function class_exists;
use function count;
use function enum_exists;
use function get_declared_classes;
use function get_declared_interfaces;
use function get_declared_traits;
use function get_defined_functions;
use function get_included_files;
use function interface_exists;
use function realpath;
use function trait_exists;

/**
 * A class named after the file a scan found it in.
 */
final class ScannedClass
{
    /** @var array<string, true> real paths, read from the list of included files as it grows */
    private static array $ranFiles = [];

    private static int $readFromTheList = 0;

    /**
     * Whether asking the autoloader for the class can only answer, never crash.
     *
     * A file with several classes, loaded through a classmap or by hand, may
     * have run without declaring the one it is named after. The autoloader
     * would run it again, and PHP cannot recover from "Cannot redeclare class".
     * A file that ran and declared nothing, because the parent of its class was
     * missing, can run again.
     */
    public static function canBeLoaded(string $className, string $realPath): bool
    {
        if (self::isDeclared($className) || !self::hasRun($realPath)) {
            return true;
        }

        return !self::declaredSomething($realPath);
    }

    private static function isDeclared(string $className): bool
    {
        return class_exists($className, false)
            || interface_exists($className, false)
            || trait_exists($className, false)
            || enum_exists($className, false);
    }

    private static function hasRun(string $realPath): bool
    {
        $files = get_included_files();
        foreach (array_slice($files, self::$readFromTheList) as $file) {
            self::$ranFiles[realpath($file) ?: $file] = true;
        }

        self::$readFromTheList = count($files);

        return isset(self::$ranFiles[$realPath]);
    }

    private static function declaredSomething(string $realPath): bool
    {
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
            if (self::isFile((new ReflectionClass($name))->getFileName(), $realPath)) {
                return true;
            }
        }

        foreach (get_defined_functions()['user'] as $name) {
            if (self::isFile((new ReflectionFunction($name))->getFileName(), $realPath)) {
                return true;
            }
        }

        return false;
    }

    private static function isFile(string|false $file, string $realPath): bool
    {
        return $file !== false && ($file === $realPath || realpath($file) === $realPath);
    }
}
