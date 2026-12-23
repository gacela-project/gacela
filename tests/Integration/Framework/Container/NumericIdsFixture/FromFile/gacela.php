<?php

declare(strict_types=1);

use Gacela\Framework\Bootstrap\GacelaConfig;
use GacelaTest\Integration\Framework\Container\NumericIdsFixture\FromFile\Declared;

return static function (GacelaConfig $config): void {
    if (Declared::$byTheTest instanceof Closure) {
        (Declared::$byTheTest)($config);
    }
};
