<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ServiceMapMigration;

use function count;

/**
 * What migrating one file would do. The rewritten code is not saved here, so
 * `--dry-run` and the real run compute the same result.
 */
final class MigrationResult
{
    /**
     * @param list<string> $declared `Class::accessor()` for each attribute added
     * @param ?string $problem why a file that may need the attribute was left as it is
     */
    public function __construct(
        public readonly string $path,
        public readonly string $migratedCode,
        public readonly array $declared,
        public readonly ?string $problem = null,
    ) {
    }

    public static function unchanged(string $path, string $code): self
    {
        return new self($path, $code, []);
    }

    public static function leftAlone(string $path, string $code, string $problem): self
    {
        return new self($path, $code, [], $problem);
    }

    public function hasChanges(): bool
    {
        return $this->declared !== [];
    }

    public function declaredCount(): int
    {
        return count($this->declared);
    }
}
