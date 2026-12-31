<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Console\CacheWarm\UnbuildableModule;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFactory;
use RuntimeException;

/**
 * @extends AbstractFactory<AbstractConfig>
 */
final class UnbuildableModuleFactory extends AbstractFactory
{
    public function __construct()
    {
        throw new RuntimeException('no database <here>');
    }
}
