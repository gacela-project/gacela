<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use function implode;
use function in_array;
use function sprintf;

/**
 * Refuses an option value the command does not accept. Falling back to the
 * default would make `--format=jsno` print the text report and exit 0.
 */
final class ConsoleChoice
{
    /**
     * The message for a value the command does not accept, or null when it does.
     *
     * @param non-empty-list<string> $allowed
     */
    public static function unknown(string $option, string $value, array $allowed): ?string
    {
        if (in_array($value, $allowed, true)) {
            return null;
        }

        return sprintf(
            '<error>Unknown %s "%s". Use one of: %s</error>',
            $option,
            $value,
            implode(', ', $allowed),
        );
    }
}
