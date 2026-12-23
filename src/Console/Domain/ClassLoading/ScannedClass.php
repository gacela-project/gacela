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
use function is_file;
use function realpath;
use function stat;
use function trait_exists;

/**
 * A class named after the file a scan found it in.
 */
final class ScannedClass
{
    /** @var array<string, true> identities, read from the list of included files as it grows */
    private static array $ranFiles = [];

    private static int $readFromTheList = 0;

    /** @var array<string, true> identities of the files that declared a class or a function */
    private static array $declaringFiles = [];

    /** @var array<string, true> the declarations read into the list above */
    private static array $readDeclarations = [];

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
            self::$ranFiles[self::identityOf($file)] = true;
        }

        self::$readFromTheList = count($files);

        return isset(self::$ranFiles[self::identityOf($realPath)]);
    }

    /**
     * PHP keeps the path a file was included by. On macOS and Windows the same
     * file answers to any letter case, and `realpath()` may keep that case.
     */
    private static function identityOf(string $path): string
    {
        // Asked first: an included file can be gone by now, and an error handler
        // sees the warning of stat() even when it is silenced.
        $stat = is_file($path) ? @stat($path) : false;

        return $stat !== false && $stat['ino'] !== 0
            ? $stat['dev'] . ':' . $stat['ino']
            : (realpath($path) ?: $path);
    }

    private static function declaredSomething(string $realPath): bool
    {
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
            if (!isset(self::$readDeclarations[$name])) {
                self::readDeclaration($name, (new ReflectionClass($name))->getFileName());
            }
        }

        foreach (get_defined_functions()['user'] as $name) {
            if (!isset(self::$readDeclarations[$name . '()'])) {
                self::readDeclaration($name . '()', (new ReflectionFunction($name))->getFileName());
            }
        }

        return isset(self::$declaringFiles[self::identityOf($realPath)]);
    }

    private static function readDeclaration(string $name, string|false $file): void
    {
        self::$readDeclarations[$name] = true;
        if ($file !== false) {
            self::$declaringFiles[self::identityOf($file)] = true;
        }
    }
}
