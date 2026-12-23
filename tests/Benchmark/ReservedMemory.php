<?php

declare(strict_types=1);

namespace GacelaTest\Benchmark;

use function memory_reset_peak_usage;
use function str_repeat;

/**
 * PHP asks the system for memory in blocks of 2 MB, and phpbench turns the
 * garbage collector off, so a benchmark that repeats a bootstrap grows into a
 * new block at some point. Whether the clock was running by then depended on
 * the size of the source files.
 *
 * The blocks are taken here instead, before anything is measured.
 */
final class ReservedMemory
{
    private const int PIECE = 32 * 1024;

    private const int PIECES_IN_A_BLOCK = 60;

    private const int BLOCKS = 8;

    /** @var list<string> one piece of each block, or PHP would hand the block back */
    private static array $held = [];

    public static function take(): void
    {
        $pieces = [];
        for ($i = 0; $i < self::BLOCKS * self::PIECES_IN_A_BLOCK; ++$i) {
            $pieces[] = str_repeat('.', self::PIECE);
        }

        foreach ($pieces as $i => $piece) {
            if ($i % self::PIECES_IN_A_BLOCK === 0) {
                self::$held[] = $piece;
            }
        }

        unset($pieces, $piece);
        memory_reset_peak_usage();
    }
}
