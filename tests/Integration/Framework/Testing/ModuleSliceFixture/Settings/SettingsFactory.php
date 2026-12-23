<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Settings;

use Gacela\Framework\AbstractFactory;

final class SettingsFactory extends AbstractFactory
{
    /**
     * @return list<mixed>
     */
    public function provided(): array
    {
        return [
            $this->getProvidedDependency(SettingsProvider::BUILT),
            $this->getProvidedDependency(SettingsProvider::PLAIN),
        ];
    }
}
