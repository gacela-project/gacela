<?php

declare(strict_types=1);

namespace Gacela\Console\Domain;

use LogicException;
use Throwable;

use function sprintf;

final class ConsoleException extends LogicException
{
    public static function composerJsonNotFound(): self
    {
        return new self('composer.json file not found but it is required.');
    }

    public static function composerJsonNotUsable(string $reason, ?Throwable $previous = null): self
    {
        return new self('composer.json cannot be used: ' . $reason, previous: $previous);
    }

    public static function templateNotProvided(string $filename): self
    {
        return new self(sprintf("No template for '%s': the Provider of the console returned none.", $filename));
    }
}
