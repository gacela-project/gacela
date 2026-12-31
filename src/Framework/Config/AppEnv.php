<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use Gacela\Framework\Exception\ConfigDimensionException;

use function getenv;

/**
 * Single source of truth for the application environment name.
 */
final class AppEnv
{
    /**
     * @throws ConfigDimensionException when the value could not be part of a path
     */
    public static function current(): string
    {
        $env = getenv('APP_ENV') ?: '';

        // Same rule as a declared dimension: the value becomes part of a path.
        ConfigDimensions::assertValueCanReachAPath('APP_ENV', $env);

        return $env;
    }
}
