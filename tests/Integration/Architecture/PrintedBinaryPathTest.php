<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function dirname;
use function file_get_contents;
use function in_array;
use function is_array;
use function preg_match;
use function sprintf;
use function token_get_all;

use const T_CONSTANT_ENCAPSED_STRING;
use const T_ENCAPSED_AND_WHITESPACE;

/**
 * `bin/gacela` exists in this repository only. A project that installed Gacela
 * has `vendor/bin/gacela`, so that is the command a message must print.
 */
final class PrintedBinaryPathTest extends TestCase
{
    public function test_no_message_prints_the_path_only_this_repository_has(): void
    {
        $found = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token)
                    && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && preg_match('~(?<![/\w])bin/gacela~', $token[1]) === 1
                ) {
                    $found[] = sprintf('%s:%d', $file->getFilename(), $token[2]);
                }
            }
        }

        self::assertSame([], $found, 'Print `vendor/bin/gacela` instead.');
    }
}
