<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused;

trait CallingTrait
{
    public function run(): mixed
    {
        return $this->getFacade();
    }
}
