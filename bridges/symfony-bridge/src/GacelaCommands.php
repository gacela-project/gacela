<?php

declare(strict_types=1);

namespace Gacela\SymfonyBridge;

use Gacela\Console\Infrastructure\Command\CommandCatalog;
use Symfony\Component\Console\Command\Command;

/**
 * Gacela's commands and their names, read from the commands themselves.
 *
 * @internal
 */
final class GacelaCommands
{
    /**
     * Constructing a command is safe while Symfony's container is still being
     * compiled: see {@see CommandCatalog}.
     *
     * @return array<class-string<Command>, string>
     */
    public static function names(): array
    {
        $names = [];

        foreach (CommandCatalog::instances('') as $command) {
            $names[$command::class] = (string)$command->getName();
        }

        return $names;
    }
}
