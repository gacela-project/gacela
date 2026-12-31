<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use Gacela\Framework\AbstractFacade;
use Throwable;

use function class_exists;
use function is_subclass_of;

/**
 * Whether a class is a Gacela Facade. Asked of the class and not of its name,
 * because libraries use `*Facade` too. Read by reflection, so PHPStan and Psalm
 * agree.
 */
final class FacadeSurface
{
    /**
     * False for anything that cannot be loaded: "cannot tell" is "no finding"
     * in this layer, and autoloading runs project code that may throw.
     */
    public static function isFacade(string $class): bool
    {
        try {
            return class_exists($class) && is_subclass_of($class, AbstractFacade::class);
        } catch (Throwable) {
            return false;
        }
    }
}
