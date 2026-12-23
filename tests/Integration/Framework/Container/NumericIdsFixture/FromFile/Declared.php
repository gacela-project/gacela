<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container\NumericIdsFixture\FromFile;

use Closure;

/**
 * What the `gacela.php` beside this class declares, so each test chooses it.
 */
final class Declared
{
    public static ?Closure $byTheTest = null;
}
