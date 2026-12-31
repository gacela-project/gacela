<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ClassLoading;

use SplFileInfo;

use function str_contains;
use function str_starts_with;
use function strpos;
use function substr;

use const DIRECTORY_SEPARATOR;

/**
 * Which files a project scan reads, so every command that walks the module
 * paths covers the same ones.
 *
 * @internal
 */
final class ScannedFile
{
    /**
     * The real path of a project's own PHP file, or null for anything else.
     */
    public static function pathOf(SplFileInfo $fileInfo): ?string
    {
        $realPath = $fileInfo->getRealPath();

        if ($realPath === false
            || !$fileInfo->isFile()
            || $fileInfo->getExtension() !== 'php'
            || str_starts_with($fileInfo->getFilename(), '.')
            || str_contains($realPath, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $realPath;
    }

    /**
     * The short class name PSR-4 expects the file to declare.
     */
    public static function classNameOf(SplFileInfo $fileInfo): string
    {
        $filename = $fileInfo->getFilename();
        $dotPosition = strpos($filename, '.');

        return $dotPosition === false ? $filename : substr($filename, 0, $dotPosition);
    }
}
