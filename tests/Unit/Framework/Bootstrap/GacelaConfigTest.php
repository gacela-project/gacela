<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\Bootstrap;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Config\Schema\ConfigType;
use Gacela\Framework\Dto\Schema\DtoType;
use Gacela\Framework\Dto\Schema\MalformedDtoSchemaException;
use Gacela\Framework\Health\HealthCheckRegistry;
use Gacela\Framework\Health\HealthStatus;
use Gacela\Framework\Health\ModuleHealthCheckInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class GacelaConfigTest extends TestCase
{
    protected function setUp(): void
    {
        HealthCheckRegistry::reset();
    }

    protected function tearDown(): void
    {
        HealthCheckRegistry::reset();
    }

    public function test_add_app_config_key_values_preserves_integer_keys_and_later_values(): void
    {
        $config = (new GacelaConfig())
            ->addAppConfigKeyValues(['404' => 'missing', 'name' => 'before'])
            ->addAppConfigKeyValues([500 => 'error', 404 => 'not-found', 'name' => 'after']);

        self::assertSame([404 => 'not-found', 'name' => 'after', 500 => 'error'], $config->toTransfer()->configKeyValues);
    }

    public function test_declare_config_schema_preserves_integer_keys_and_later_values(): void
    {
        $replacement = ConfigType::string();
        $error = ConfigType::int();
        $config = (new GacelaConfig())
            ->declareConfigSchema([404 => ConfigType::bool()])
            ->declareConfigSchema([500 => $error, 404 => $replacement]);

        self::assertSame([404 => $replacement, 500 => $error], $config->toTransfer()->configSchema);
    }

    public function test_default_php_config_registers_default_paths(): void
    {
        $closure = GacelaConfig::defaultPhpConfig();
        $config = new GacelaConfig();

        $closure($config);

        $dto = $config->toTransfer();

        $paths = $dto->appConfigBuilder->build();
        self::assertCount(1, $paths);
        self::assertSame('config/*.php', $paths[0]->path());
        self::assertSame('config/local.php', $paths[0]->pathLocal());
    }

    public function test_app_module_paths_default_to_null_in_transfer(): void
    {
        $config = new GacelaConfig();

        self::assertNull($config->toTransfer()->appModulePaths);
    }

    public function test_get_external_service_reports_numeric_string_key_zero_not_none(): void
    {
        $config = new GacelaConfig();
        $config->addExternalService('0', 'value');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Available keys: 0');

        $config->getExternalService('missing');
    }

    public function test_get_external_service_reports_none_when_no_services_registered(): void
    {
        $config = new GacelaConfig();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Available keys: none');

        $config->getExternalService('missing');
    }

    public function test_set_app_module_paths_exposes_list_on_transfer(): void
    {
        $config = new GacelaConfig();

        $returned = $config->setAppModulePaths(['src/php', '/abs/path']);

        self::assertSame($config, $returned);
        self::assertSame(['src/php', '/abs/path'], $config->toTransfer()->appModulePaths);
    }

    public function test_add_binding_if_registers_a_default_when_absent(): void
    {
        $config = new GacelaConfig();

        $config->addBindingIf('App\\Port', 'App\\Adapter');

        self::assertSame(
            ['App\\Port' => 'App\\Adapter'],
            $config->toTransfer()->bindingsBuilder->build(),
        );
    }

    public function test_add_binding_if_does_not_override_an_existing_binding(): void
    {
        $config = new GacelaConfig();

        $config->addBinding('App\\Port', 'App\\Existing');
        $config->addBindingIf('App\\Port', 'App\\Override');

        self::assertSame(
            ['App\\Port' => 'App\\Existing'],
            $config->toTransfer()->bindingsBuilder->build(),
        );
    }

    public function test_add_health_check_collects_class_string(): void
    {
        $config = new GacelaConfig();

        $config->addHealthCheck(GacelaConfigTestFakeHealthCheck::class);

        self::assertSame(
            [GacelaConfigTestFakeHealthCheck::class],
            HealthCheckRegistry::all(),
        );
    }

    public function test_add_health_check_collects_instance(): void
    {
        $config = new GacelaConfig();
        $instance = new GacelaConfigTestFakeHealthCheck();

        $config->addHealthCheck($instance);

        self::assertSame([$instance], HealthCheckRegistry::all());
    }

    public function test_add_health_check_is_fluent(): void
    {
        $config = new GacelaConfig();

        $result = $config->addHealthCheck(GacelaConfigTestFakeHealthCheck::class);

        self::assertSame($config, $result);
    }

    public function test_add_health_check_preserves_registration_order(): void
    {
        $config = new GacelaConfig();
        $instance = new GacelaConfigTestFakeHealthCheck();

        $config
            ->addHealthCheck(GacelaConfigTestFakeHealthCheck::class)
            ->addHealthCheck($instance);

        self::assertSame(
            [GacelaConfigTestFakeHealthCheck::class, $instance],
            HealthCheckRegistry::all(),
        );
    }

    public function test_add_health_check_defaults_to_empty_list(): void
    {
        new GacelaConfig();

        self::assertSame([], HealthCheckRegistry::all());
    }

    public function test_extend_gacela_config_accumulates_across_calls(): void
    {
        $config = (new GacelaConfig())
            ->extendGacelaConfig('FirstConfigToExtend')
            ->extendGacelaConfig('SecondConfigToExtend');

        self::assertSame(
            ['FirstConfigToExtend', 'SecondConfigToExtend'],
            $config->toTransfer()->gacelaConfigsToExtend,
        );
    }

    public function test_add_plugin_accumulates_across_calls(): void
    {
        $pluginA = static function (): void {
        };
        $pluginB = static function (): void {
        };

        $config = (new GacelaConfig())
            ->addPlugin($pluginA)
            ->addPlugin($pluginB);

        self::assertSame([$pluginA, $pluginB], $config->toTransfer()->plugins);
    }

    /**
     * Two sources that declare one registry add to it. An `extendGacelaConfig()`
     * class runs on the same configuration as the closure that names it, so its
     * handlers arrive as a second call.
     */
    public function test_a_second_call_for_one_handler_registry_adds_to_it(): void
    {
        $config = (new GacelaConfig())
            ->addHandlerRegistry('payments', ['card' => 'App\Card', 1 => 'App\First'])
            ->addHandlerRegistry('payments', ['paypal' => 'App\Paypal', 1 => 'App\Second']);

        self::assertSame(
            ['card' => 'App\Card', 1 => 'App\Second', 'paypal' => 'App\Paypal'],
            $config->toTransfer()->handlerRegistries['payments'] ?? [],
        );
    }

    public function test_a_class_added_twice_to_a_plugin_stack_keeps_its_first_position(): void
    {
        $config = (new GacelaConfig())
            ->addPluginStack('App\Decorator', ['App\Vat'])
            ->addPluginStack('App\Decorator', ['App\Terms', 'App\Vat', 'App\Terms']);

        self::assertSame(['App\Vat', 'App\Terms'], $config->toTransfer()->pluginStacks['App\Decorator'] ?? []);
    }

    /**
     * The union rule is enforced when two *sources* are merged, and was not
     * when one source declared the same class twice -- the accumulator simply
     * overwrote, so `couponCode` silently went from `?string` to `?int` and the
     * generated class changed under everyone already reading it. The reason for
     * the rule does not depend on where the second declaration sits.
     */
    public function test_redeclaring_a_property_differently_in_one_source_is_refused(): void
    {
        $config = (new GacelaConfig())
            ->declareDtoSchema('App\Order', ['couponCode' => DtoType::string()]);

        $this->expectException(MalformedDtoSchemaException::class);
        $this->expectExceptionMessage('never redefined');

        $config->declareDtoSchema('App\Order', ['couponCode' => DtoType::int()]);
    }

    public function test_declaring_more_properties_for_one_class_unions_them(): void
    {
        $config = (new GacelaConfig())
            ->declareDtoSchema('App\Order', ['reference' => DtoType::string()->required()])
            ->declareDtoSchema('App\Order', ['giftMessage' => DtoType::string()]);

        self::assertSame(
            ['reference', 'giftMessage'],
            array_keys($config->toTransfer()->dtoSchema['App\Order'] ?? []),
        );
    }

    /**
     * A description is prose about the property, not part of its shape, so the
     * same comparison the source merge uses has to be the one applied here.
     */
    public function test_redeclaring_a_property_identically_is_allowed(): void
    {
        $config = (new GacelaConfig())
            ->declareDtoSchema('App\Order', ['total' => DtoType::int()->required()->describe('cents')])
            ->declareDtoSchema('App\Order', ['total' => DtoType::int()->required()->describe('minor units')]);

        self::assertSame(['total'], array_keys($config->toTransfer()->dtoSchema['App\Order'] ?? []));
    }
}

final class GacelaConfigTestFakeHealthCheck implements ModuleHealthCheckInterface
{
    public function checkHealth(): HealthStatus
    {
        return HealthStatus::healthy();
    }

    public function getModuleName(): string
    {
        return 'GacelaConfigTestFake';
    }
}
