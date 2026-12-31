<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\IdeMeta;

/**
 * Where the generated metadata lives. PhpStorm only looks in the project tree,
 * and reads every file in a `.phpstorm.meta.php` directory. The directory form
 * keeps a hand-written root meta file from being overwritten.
 */
final class IdeMetadataPath
{
    public const DIRECTORY = '.phpstorm.meta.php';

    public const FILENAME = 'gacela.meta.php';

    public static function directoryIn(string $appRootDir): string
    {
        return rtrim($appRootDir, '/\\') . DIRECTORY_SEPARATOR . self::DIRECTORY;
    }

    public static function fileIn(string $appRootDir): string
    {
        return self::directoryIn($appRootDir) . DIRECTORY_SEPARATOR . self::FILENAME;
    }
}
