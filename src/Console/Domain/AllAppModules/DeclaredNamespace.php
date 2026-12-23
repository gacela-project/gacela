<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use function preg_match;

final class DeclaredNamespace
{
    public static function of(string $fileContent): string
    {
        $comment = '(?:/\*.*?\*/|//[^\r\n]*|\#(?!\[)[^\r\n]*)';
        $header = '(?:^\s*|\A<\?php\s+)(?:(?:' . $comment . '|declare\s*\([^)]*\)\s*;)\s*)*';

        // The high bytes are what a letter outside ASCII is made of, and PHP
        // allows them in a name. Keywords are case-insensitive.
        $name = '[\w\x80-\xff\\\\]+';
        $gap = '(?:\s|' . $comment . ')';

        return preg_match('~' . $comment . '(*SKIP)(*F)|' . $header . 'namespace' . $gap . '+(' . $name . ')' . $gap . '*[;{]~msi', $fileContent, $matches) === 1
            ? $matches[1]
            : '';
    }
}
