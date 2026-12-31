<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\FileContent;

use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;

/**
 * Reads a json file. Absent, unreadable and malformed all give null, because the
 * callers inspect a manifest they do not own and treat the three alike.
 */
final class JsonFile
{
    /**
     * @return array<array-key, mixed>|null
     */
    public static function decode(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }
}
