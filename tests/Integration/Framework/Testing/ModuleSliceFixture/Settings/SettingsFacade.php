<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Settings;

use Gacela\Framework\AbstractFacade;

/**
 * @extends AbstractFacade<SettingsFactory>
 */
final class SettingsFacade extends AbstractFacade
{
    /**
     * @return list<mixed>
     */
    public function provided(): array
    {
        return $this->getFactory()->provided();
    }
}
