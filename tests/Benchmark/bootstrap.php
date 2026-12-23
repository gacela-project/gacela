<?php

declare(strict_types=1);

// Not relative to this file: CI benchmarks both commits with one copy of it,
// kept outside the repository.
require_once getcwd() . '/vendor/autoload.php';

/**
 * PHP asks the system for memory in blocks of 2 MB, and phpbench turns the
 * garbage collector off, so a benchmark that repeats a bootstrap grows into a
 * new block at some point. Whether the clock was running by then depended on
 * the size of the source files.
 *
 * The blocks are taken here instead, before anything is measured.
 */
function takeMemoryBeforeTheClockStarts(int $bytes): void
{
    /** @var list<string> $held one piece of each block, or PHP would hand the block back */
    static $held = [];

    $pieces = [];
    $taken = memory_get_usage(true);
    $wanted = $taken + $bytes;

    // 1024 pieces are twice what 16 MB need. With USE_ZEND_ALLOC=0 the figure
    // stays 0, and nothing else would end the loop.
    while ($taken < $wanted && \count($pieces) < 1024) {
        $piece = str_repeat('.', 32 * 1024);
        $pieces[] = $piece;

        if (memory_get_usage(true) > $taken) {
            $taken = memory_get_usage(true);
            $held[] = $piece;
        }
    }

    unset($pieces, $piece);
    memory_reset_peak_usage();
}

takeMemoryBeforeTheClockStarts(16 * 1024 * 1024);
