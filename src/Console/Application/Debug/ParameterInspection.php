<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use function ltrim;

final class ParameterInspection
{
    public function __construct(
        public readonly string $name,
        public readonly string $renderedType,
        public readonly ParameterStatus $status,
        public readonly string $detail,
    ) {
    }

    public function isResolvable(): bool
    {
        return $this->status->isResolvable();
    }

    /**
     * @return array{name: string, type: string, status: string, detail: string, resolvable: bool}
     */
    public function toArray(): array
    {
        return [
            // Without the `$` the text prints: a document is matched against a
            // reflection parameter rather than read.
            'name' => ltrim($this->name, '$'),
            'type' => $this->renderedType,
            'status' => $this->status->value,
            'detail' => $this->detail,
            'resolvable' => $this->isResolvable(),
        ];
    }
}
