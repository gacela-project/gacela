<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm\CrossModuleFixture\User;

final class SecondTraitUser
{
    use NamesTheOtherModuleInATrait;
}
