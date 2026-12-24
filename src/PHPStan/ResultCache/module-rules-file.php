<?php

declare(strict_types=1);

use Gacela\PHPStan\ResultCache\ModuleRulesFileMeta;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

// A PHPStan config in PHP, because PHPStan has this interface since 2.1.2, and
// does not start with a service whose interface is missing.
return interface_exists(ResultCacheMetaExtension::class) ? [
    'services' => [
        [
            'class' => ModuleRulesFileMeta::class,
            'tags' => ['phpstan.resultCacheMetaExtension'],
            'arguments' => ['rulesFile' => '%gacelaModules.rulesFile%', 'name' => 'gacela-modules-setting'],
        ],
    ],
] : [];
