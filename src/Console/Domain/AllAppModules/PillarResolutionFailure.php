<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use Throwable;

/**
 * Why a pillar resolved to nothing, when something was thrown. It lets `doctor`
 * tell "no such pillar" from "the pillar failed to build".
 *
 * Holds the class and message, not the `Throwable`, whose stack trace would stay
 * in memory with the `AppModule`.
 */
final class PillarResolutionFailure
{
    private function __construct(
        public readonly string $exceptionClass,
        public readonly string $message,
    ) {
    }

    public static function from(Throwable $throwable): self
    {
        return new self($throwable::class, $throwable->getMessage());
    }
}
