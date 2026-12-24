<?php

declare(strict_types=1);

namespace Gacela\PHPStan\ResultCache;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

use function hash_file;
use function is_file;

/**
 * PHPStan answers from its result cache as long as the analysed files stay the
 * same, and the declared module rules are in none of them. After an edit of the
 * rules it repeated the old findings, and reported nothing for a new rule.
 */
final class ModuleRulesFileMeta implements ResultCacheMetaExtension
{
    private readonly string $rulesFile;

    /**
     * @param ?string $rulesFile null without `parameters.gacela.modules.rulesFile`: a rule
     *                           that is registered by hand most often reads the usual name
     */
    public function __construct(?string $rulesFile = null)
    {
        $this->rulesFile = $rulesFile ?? 'module-rules.json';
    }

    public function getKey(): string
    {
        return 'gacela-module-rules:' . $this->rulesFile;
    }

    public function getHash(): string
    {
        return is_file($this->rulesFile) ? (string) hash_file('sha256', $this->rulesFile) : 'none';
    }
}
