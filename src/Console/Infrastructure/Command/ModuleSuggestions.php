<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Framework\Exception\ErrorSuggestionHelper;

use function array_map;
use function array_unique;
use function array_values;
use function ltrim;
use function str_replace;
use function strpbrk;

/**
 * The modules a filter that matched nothing probably meant.
 */
final class ModuleSuggestions
{
    /**
     * @param list<AppModule> $modules every module of the project, not the filtered ones
     *
     * @return string text to print, or '' when nothing is close
     */
    public static function for(string $filter, array $modules): string
    {
        // A filter with a separator names a namespace, so it is compared with
        // whole names: against `Blog` alone, `App/Blg` would look unrelated.
        $qualified = strpbrk($filter, '/\\') !== false;

        $names = array_map(
            static fn (AppModule $module): string => $qualified ? $module->fullModuleName() : $module->moduleName(),
            $modules,
        );

        return ltrim(ErrorSuggestionHelper::suggestSimilar(
            str_replace('/', '\\', $filter),
            array_values(array_unique($names)),
        ));
    }
}
