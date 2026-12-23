<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Framework\MissingFile;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\ClassResolver\Provider\ProviderNotFoundException;
use Gacela\Framework\Gacela;
use PHPUnit\Framework\TestCase;

use function restore_error_handler;
use function set_error_handler;

use const E_USER_DEPRECATED;

final class FeatureTest extends TestCase
{
    protected function setUp(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
        });
    }

    public function test_missing_factory_module(): void
    {
        $facade = new MissingFactoryFile\Facade();

        self::assertInstanceOf(AbstractFactory::class, $facade->getFactory());
    }

    public function test_missing_config_module(): void
    {
        $facade = new MissingConfigFile\Facade();

        self::assertInstanceOf(AbstractConfig::class, $facade->getConfig());
    }

    public function test_missing_provider_module(): void
    {
        $this->expectException(ProviderNotFoundException::class);
        $this->expectExceptionMessage('": the module has no Provider.');

        $facade = new MissingProviderFile\Facade();
        $facade->error();
    }

    /**
     * The registration is right, so the message has to point at the module.
     */
    public function test_a_module_without_a_provider_is_told_that_the_application_has_the_service(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->addLazy('non-existing-service', static fn (): string => 'it does exist');
        });

        $this->expectException(ProviderNotFoundException::class);
        $this->expectExceptionMessage('"non-existing-service" is registered for the application');

        (new MissingProviderFile\Facade())->error();
    }

    /**
     * The other half of the Provider story. `getProvidedDependency()` raises
     * `ProviderNotFoundException` only when the module has no Provider at all;
     * with a Provider that registers nothing, it falls through to the container
     * and a key nobody provided comes back as `null`.
     *
     * Deprecated: 3.0 throws instead. Until then the null still comes back, with
     * a notice naming the Factory and the id.
     */
    public function test_a_provided_dependency_nobody_registered_comes_back_null_and_is_reported(): void
    {
        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $service = (new MissingContainerServiceKey\Facade())->domainService();
        } finally {
            restore_error_handler();
        }

        self::assertNull($service);
        self::assertCount(1, $notices);
        self::assertStringContainsString(MissingContainerServiceKey\Factory::class, $notices[0]);
        self::assertStringContainsString('"non-existing-service"', $notices[0]);
    }

    /**
     * A Facade+Factory-only module -- what `make:module --minimal` scaffolds --
     * has no Provider, but make() autowires by type and needs no bindings.
     */
    public function test_make_autowires_without_a_provider(): void
    {
        $factory = new MissingProviderFile\Factory();

        self::assertInstanceOf(
            MissingProviderFile\DomainService::class,
            $factory->makeDomainService(),
        );
    }
}
