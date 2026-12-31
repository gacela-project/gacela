<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\AllAppModules;

use Gacela\Framework\Plugins\Membership\MembershipScanner;

use function in_array;

/**
 * Decides which directories the module scan does not descend into, because
 * without `appModulePaths` it starts at the project root.
 *
 * Only hidden directories and the two dependency trees are skipped. Skipping
 * others, such as `build/` or `data/`, could miss a module without a message.
 */
final class ExcludedDirectories
{
    public function isExcluded(string $directoryName): bool
    {
        return str_starts_with($directoryName, '.')
            || in_array($directoryName, MembershipScanner::EXCLUDED_DIRECTORIES, true);
    }
}
