<?php

declare(strict_types=1);

namespace Gacela\Console\Testing;

use RuntimeException;
use Throwable;

use function sprintf;

/**
 * The test's own setup is wrong, for example a missing rules file. Kept apart from
 * an assertion failure, which means the application broke a boundary.
 */
final class ModuleAssertionException extends RuntimeException
{
    public static function unreadableFile(string $path, string $label): self
    {
        return new self(sprintf('Cannot read the %s: "%s".', $label, $path));
    }

    public static function invalidJson(string $path, string $label, string $reason, ?Throwable $previous = null): self
    {
        return new self(sprintf('The %s "%s" is not valid JSON: %s', $label, $path, $reason), previous: $previous);
    }

    public static function notAListOfEntries(string $path, string $label): self
    {
        return new self(sprintf('The %s "%s" must contain a JSON array.', $label, $path));
    }
}
