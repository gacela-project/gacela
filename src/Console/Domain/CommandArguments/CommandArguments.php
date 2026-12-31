<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\CommandArguments;

use function strrpos;
use function substr;

final class CommandArguments
{
    public function __construct(
        private readonly string $namespace,
        private readonly string $directory,
    ) {
    }

    public function namespace(): string
    {
        return $this->namespace;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * The module's name, which prefixes its class names: the last segment of its
     * namespace. The directory, such as `modules/billing-core/`, may not be a valid
     * class name.
     */
    public function basename(): string
    {
        $position = strrpos($this->namespace, '\\');

        return $position === false ? $this->namespace : substr($this->namespace, $position + 1);
    }
}
