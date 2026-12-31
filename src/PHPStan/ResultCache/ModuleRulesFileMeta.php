<?php

declare(strict_types=1);

namespace Gacela\PHPStan\ResultCache;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

use function hash_file;
use function is_file;

/**
 * Adds the module rules file to PHPStan's result cache key. Otherwise an edit of
 * the rules would keep the old findings, because no analysed file changed.
 */
final class ModuleRulesFileMeta implements ResultCacheMetaExtension
{
    private readonly string $rulesFile;

    /**
     * @param ?string $rulesFile null without `parameters.gacelaModules.rulesFile`: a rule
     *                           that is registered by hand most often reads the usual name
     * @param string  $name      PHPStan stops when two of these have the same key, and a
     *                           project may register one by hand for the same file
     */
    public function __construct(
        ?string $rulesFile = null,
        private readonly string $name = 'gacela-module-rules',
    ) {
        $this->rulesFile = $rulesFile ?? 'module-rules.json';
    }

    public function getKey(): string
    {
        return $this->name . ':' . $this->rulesFile;
    }

    public function getHash(): string
    {
        return is_file($this->rulesFile) ? (string) hash_file('sha256', $this->rulesFile) : 'none';
    }
}
