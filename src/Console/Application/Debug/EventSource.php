<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

/**
 * Who declared an event: the framework, or the application reading the report.
 */
enum EventSource: string
{
    case Framework = 'framework';

    case Project = 'project';

    /**
     * Framework first in every report. A number, so renaming a case does not change
     * the order.
     */
    public function order(): int
    {
        return $this === self::Framework ? 0 : 1;
    }
}
