<?php

declare(strict_types=1);

use Gacela\Framework\Bootstrap\GacelaConfig;
use GacelaTest\Integration\Framework\Bootstrap\ResetFromGacelaFile\Counted\Runs;

return static function (GacelaConfig $config): void {
    Runs::$sources[] = 'gacela.php';
    $config->resetInMemoryCache();
    $config->addAppConfigKeyValue('from-file', 'read');
};
