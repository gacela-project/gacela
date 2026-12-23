<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\UserCalls;

final class OwnHelper
{
    public function help(): string
    {
        return '?';
    }
}
