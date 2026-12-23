<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Testing\ModuleSliceFixture\Settings;

use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;
use Gacela\Framework\Container\Container;

/**
 * Two ways to provide a value: built when asked for, and set as it is.
 */
final class SettingsProvider extends AbstractProvider
{
    public const string BUILT = 'SETTINGS_BUILT';

    public const string PLAIN = 'SETTINGS_PLAIN';

    public function provideModuleDependencies(Container $container): void
    {
        $container->set(self::PLAIN, 'the real plain value');
    }

    #[Provides(self::BUILT)]
    public function built(): string
    {
        return 'the real built value';
    }
}
