<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ClassLoading;

use Composer\Autoload\ClassLoader;
use ReflectionClass;
use ReflectionFunction;

use function array_keys;
use function array_slice;
use function class_exists;
use function count;
use function enum_exists;
use function fileinode;
use function get_declared_classes;
use function get_declared_interfaces;
use function get_declared_traits;
use function get_defined_functions;
use function get_included_files;
use function interface_exists;
use function is_file;
use function ltrim;
use function realpath;
use function strtolower;
use function trait_exists;

/**
 * A class named after the file a scan found it in.
 */
final class ScannedClass
{
    /** @var array<string, array<string, true>> real paths by their lower case, read from the list of included files as it grows */
    private static array $ranFiles = [];

    private static int $readFromTheList = 0;

    /** @var array<string, array<string, true>> the files that declared a class or a function, by the same key */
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
     *
     * @phpstan-impure asking for the class in between changes the answer
     */
    public static function canBeLoaded(string $className, string $realPath): bool
    {
        if (self::isDeclared($className) || !self::hasRun($realPath)) {
            return true;
        }

        return !self::declaredSomething($realPath);
    }

    /**
     * Whether a name from the configuration or an attribute of the project is a
     * class or an interface. A search may have run its file already.
     *
     * @phpstan-assert-if-true =class-string $name
     *
     * @psalm-assert-if-true class-string $name
     */
    public static function exists(string $name): bool
    {
        $name = ltrim($name, '\\');

        return $name !== '' && !self::wouldRunAgain($name) && (class_exists($name) || interface_exists($name, false));
    }

    /**
     * Whether Composer has a file for the class that ran and declares others.
     */
    public static function wouldRunAgain(string $className): bool
    {
        foreach (ClassLoader::getRegisteredLoaders() as $classLoader) {
            $file = $classLoader->findFile($className);
            if ($file !== false && !self::canBeLoaded($className, (string) realpath($file))) {
                return true;
            }
        }

        return false;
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
            $path = realpath($file) ?: $file;
            self::$ranFiles[strtolower($path)][$path] = true;
        }

        self::$readFromTheList = count($files);

        return self::holds(self::$ranFiles, $realPath);
    }

    /**
     * PHP keeps the path a file was included by. On macOS and Windows the same
     * file answers to any letter case, and `realpath()` may keep that case. The
     * inode only settles that: Linux gives the one of a deleted file to the
     * next new file, so it says nothing about two different names.
     *
     * @param array<string, array<string, true>> $files
     */
    private static function holds(array $files, string $realPath): bool
    {
        $sameLetters = $files[strtolower($realPath)] ?? [];
        if (isset($sameLetters[$realPath])) {
            return true;
        }

        foreach (array_keys($sameLetters) as $path) {
            if (is_file($path) && fileinode($path) === fileinode($realPath)) {
                return true;
            }
        }

        return false;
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

        return self::holds(self::$declaringFiles, $realPath);
    }

    private static function readDeclaration(string $name, string|false $file): void
    {
        self::$readDeclarations[$name] = true;
        if ($file !== false) {
            $path = realpath($file) ?: $file;
            self::$declaringFiles[strtolower($path)][$path] = true;
        }
    }
}
