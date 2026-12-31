<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use function json_encode;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * The one way a command prints a JSON document.
 *
 * @internal
 */
final class ConsoleJson
{
    /**
     * @param array<array-key, mixed> $document
     */
    public static function encode(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
