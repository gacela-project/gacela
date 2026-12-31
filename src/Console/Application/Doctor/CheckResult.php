<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor;

use function is_string;

final class CheckResult
{
    /**
     * @param list<string> $details
     */
    private function __construct(
        public readonly CheckStatus $status,
        public readonly string $title,
        public readonly array $details,
        public readonly string $remediation,
    ) {
    }

    /**
     * A check that found nothing wrong. It may still carry details and a remediation:
     * as a warning, they would fail `doctor --strict` on a correct project.
     *
     * @param string|list<string> $details
     */
    public static function ok(string $title, string|array $details = '', string $remediation = ''): self
    {
        if (is_string($details)) {
            $details = $details === '' ? [] : [$details];
        }

        return new self(CheckStatus::Ok, $title, $details, $remediation);
    }

    /**
     * @param list<string> $details
     */
    public static function warn(string $title, array $details, string $remediation = ''): self
    {
        return new self(CheckStatus::Warn, $title, $details, $remediation);
    }

    /**
     * @param list<string> $details
     */
    public static function error(string $title, array $details, string $remediation = ''): self
    {
        return new self(CheckStatus::Error, $title, $details, $remediation);
    }
}
