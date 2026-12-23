<?php

declare(strict_types=1);

use Gacela\Framework\Bootstrap\GacelaConfig;

return static function (GacelaConfig $config): void {
    $service = $config->getExternalService('project.clock');
    $config->addAppConfigKeyValue('package.saw', $service instanceof DateTimeImmutable ? $service->format('Y') : null);
};
