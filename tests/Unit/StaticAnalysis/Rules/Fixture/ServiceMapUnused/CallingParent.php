<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused;

/**
 * @method mixed getFacade()
 */
abstract class CallingParent
{
    public function run(): mixed
    {
        return $this->getFacade();
    }
}
