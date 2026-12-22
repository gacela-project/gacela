<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\Domain\AllAppModules\AppModule;

use function array_map;
use function str_replace;

/**
 * Module names offered by shell completion.
 */
final class ModuleCompletion
{
    /**
     * Written with `/`, which every module argument accepts: an unquoted `\`
     * is an escape character in the shell the name is completed into.
     *
     * @param list<AppModule> $modules
     *
     * @return list<string>
     */
    public static function names(array $modules): array
    {
        return array_map(
            static fn (AppModule $module): string => str_replace('\\', '/', $module->fullModuleName()),
            $modules,
        );
    }
}
