<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\Config;

use Gacela\Framework\AbstractConfig;

final class ReadingConfig extends AbstractConfig
{
    public function read(string $getter, string $key): mixed
    {
        return $this->{$getter}($key);
    }
}
