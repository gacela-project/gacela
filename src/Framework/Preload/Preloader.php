<?php

declare(strict_types=1);

namespace Gacela\Framework\Preload;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

use function class_exists;
use function dirname;
use function interface_exists;
use function is_dir;
use function is_file;
use function sort;
use function spl_autoload_register;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trait_exists;

/**
 * What `opcache.preload` loads.
 *
 * PHP only keeps a preloaded class when every parent, interface and trait was
 * loaded too. So the classes are loaded through an autoloader, which pulls
 * those in, and not compiled from a list of files.
 *
 * Composer's autoloader is not used: it runs every package's `files` entries,
 * and one that does I/O at load time aborts the whole preload. The few packages
 * needed are named in {@see autoloadPrefixes()} instead.
 */
final class Preloader
{
    /**
     * Requires phpunit, a dev dependency that is absent in production, where
     * loading it would be fatal.
     */
    private const EXCLUDED_NAMESPACE = 'Gacela\\Framework\\Testing\\';

    /**
     * Link every framework class into the preload image.
     *
     * @param string $gacelaRoot the package root: the directory holding `src/`
     */
    public static function run(string $gacelaRoot): PreloadResult
    {
        self::registerAutoloader(self::autoloadPrefixes($gacelaRoot));

        $linked = [];
        $skipped = [];

        foreach (self::classNames($gacelaRoot) as $className) {
            try {
                if (class_exists($className) || interface_exists($className, false) || trait_exists($className, false)) {
                    $linked[] = $className;
                } else {
                    $skipped[] = $className;
                }
            } catch (Throwable $throwable) {
                // One class that cannot link must not cost the whole image.
                $skipped[] = sprintf('%s (%s)', $className, $throwable->getMessage());
            }
        }

        return new PreloadResult($linked, $skipped);
    }

    /**
     * Every class of the framework and the packages it needs, in a stable order.
     * The container is included as a whole: classes that are only linked are still
     * read from disk on the first request.
     *
     * @return list<class-string>
     */
    public static function classNames(string $gacelaRoot): array
    {
        $classNames = [];

        foreach (self::autoloadPrefixes($gacelaRoot) as $prefix => $directory) {
            foreach (self::classNamesUnder($prefix, $directory) as $className) {
                $classNames[] = $className;
            }
        }

        sort($classNames);

        return $classNames;
    }

    /**
     * The psr-4 prefixes of Gacela's runtime closure, longest first so a lookup
     * stops at the most specific one.
     *
     * @return array<string, string>
     */
    public static function autoloadPrefixes(string $gacelaRoot): array
    {
        $vendorDir = self::vendorDir($gacelaRoot);

        $prefixes = [
            'Gacela\\Framework\\' => $gacelaRoot . '/src/Framework/',
        ];

        if ($vendorDir === null) {
            return $prefixes;
        }

        $prefixes['Gacela\\Container\\'] = $vendorDir . '/gacela-project/container/src/Container/';
        $prefixes['Psr\\Container\\'] = $vendorDir . '/psr/container/src/';
        // `Psr14EventDispatcher` implements an interface from here, and a class
        // whose interface is missing is dropped from the image.
        $prefixes['Psr\\EventDispatcher\\'] = $vendorDir . '/psr/event-dispatcher/src/';

        return $prefixes;
    }

    /**
     * The psr-4 rule: strip the prefix, the rest is the path below its directory.
     *
     * @param array<string, string> $prefixes
     */
    public static function fileFor(string $className, array $prefixes): ?string
    {
        foreach ($prefixes as $prefix => $directory) {
            if (!str_starts_with($className, $prefix)) {
                continue;
            }

            $file = $directory . str_replace('\\', '/', substr($className, strlen($prefix))) . '.php';

            if (is_file($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @return list<class-string>
     */
    private static function classNamesUnder(string $prefix, string $directory): array
    {
        $directory = rtrim($directory, '/');

        if (!is_dir($directory)) {
            return [];
        }

        $prefixLength = strlen($directory) + 1;

        $classNames = [];

        /** @var SplFileInfo $file */
        foreach (self::phpFilesIn($directory) as $file) {
            // Windows reports backslashes here, which are also the namespace
            // separator: normalize before either meaning is read into it.
            $path = str_replace('\\', '/', $file->getPathname());

            /** @var class-string $className */
            $className = $prefix . str_replace('/', '\\', substr($path, $prefixLength, -4));

            if (str_starts_with($className, self::EXCLUDED_NAMESPACE)) {
                continue;
            }

            $classNames[] = $className;
        }

        // Not sorted here, because the caller sorts the whole list.
        return $classNames;
    }

    /**
     * The vendor directory is above Gacela when it is installed as a package, and
     * inside it in the repository itself. Recognised by what it contains.
     */
    private static function vendorDir(string $gacelaRoot): ?string
    {
        $candidates = [
            dirname($gacelaRoot, 2),
            $gacelaRoot . '/vendor',
        ];

        foreach ($candidates as $candidate) {
            if (is_dir($candidate . '/psr/container/src')) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $prefixes
     */
    private static function registerAutoloader(array $prefixes): void
    {
        spl_autoload_register(static function (string $className) use ($prefixes): void {
            $file = self::fileFor($className, $prefixes);

            if ($file !== null) {
                /** @psalm-suppress UnresolvableInclude the path comes from the prefix map, resolved by fileFor() */
                require_once $file;
            }
        });
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private static function phpFilesIn(string $directory): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                yield $file;
            }
        }
    }
}
