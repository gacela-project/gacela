<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis;

use Gacela\StaticAnalysis\LoadedClass;
use Gacela\StaticAnalysis\PublicApiSurface;
use PHPUnit\Framework\TestCase;

final class LoadedClassTest extends TestCase
{
    /**
     * A file that declares another class than the one it is named after would
     * run again on a second question, and end the analysis.
     */
    public function test_the_autoloader_is_asked_once_for_a_name_without_a_class(): void
    {
        $asked = [];
        $autoload = static function (string $name) use (&$asked): void {
            $asked[] = $name;
        };
        spl_autoload_register($autoload);

        try {
            self::assertFalse(LoadedClass::exists('Renamed\\Invoice'));
            self::assertFalse(PublicApiSurface::isDeclaredOn('Renamed\\Order'));
        } finally {
            spl_autoload_unregister($autoload);
        }

        self::assertSame(['Renamed\\Invoice', 'Renamed\\Order'], $asked);
    }
}
