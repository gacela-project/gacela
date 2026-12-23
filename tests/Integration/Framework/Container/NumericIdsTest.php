<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use ArrayObject;
use Closure;
use Countable;
use Gacela\Console\Infrastructure\Command\DoctorCommand;
use Gacela\Console\Infrastructure\Command\ValidateConfigCommand;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Exception\AliasLoopException;
use Gacela\Framework\Exception\ServiceNotFoundException;
use Gacela\Framework\Gacela;
use GacelaTest\Integration\Framework\Container\NumericIdsFixture\FromFile\Declared;
use GacelaTest\Integration\Framework\Container\NumericIdsFixture\Page\PageFacade;
use GacelaTest\Integration\Framework\Container\NumericIdsFixture\Page\PageProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function iterator_to_array;

/**
 * PHP stores the array key `'404'` as the int `404`, and every id declared in
 * `gacela.php` is an array key before it reaches the container.
 */
final class NumericIdsTest extends TestCase
{
    protected function tearDown(): void
    {
        Declared::$byTheTest = null;
        Gacela::resetCache();
    }

    /**
     * @param Closure(GacelaConfig): mixed $declare
     * @param Closure(Container): mixed $read
     */
    #[DataProvider('declarations')]
    public function test_an_id_can_be_a_numeric_string(Closure $declare, Closure $read, mixed $expected): void
    {
        self::assertEquals($expected, $read($this->bootstrap($declare)));
        self::assertEquals($expected, $read($this->bootstrapFromTheFile($declare)));
    }

    /**
     * @return iterable<string, array{Closure(GacelaConfig): mixed, Closure(Container): mixed, mixed}>
     */
    public static function declarations(): iterable
    {
        $service = static fn (): ArrayObject => new ArrayObject(['service']);
        $get = static fn (Container $container): mixed => $container->get('404');

        yield 'binding' => [static fn (GacelaConfig $config): GacelaConfig => $config->addBinding('404', $service), $get, $service()];
        yield 'factory' => [static fn (GacelaConfig $config): GacelaConfig => $config->addFactory('404', $service), $get, $service()];
        yield 'lazy' => [static fn (GacelaConfig $config): GacelaConfig => $config->addLazy('404', $service), $get, $service()];
        yield 'protected' => [static fn (GacelaConfig $config): GacelaConfig => $config->addProtected('404', $service), $get, $service];
        yield 'alias' => [
            static fn (GacelaConfig $config): GacelaConfig => $config->addLazy('missing-page', $service)->addAlias('404', 'missing-page'),
            $get,
            $service(),
        ];
        yield 'handler registry' => [
            static fn (GacelaConfig $config): GacelaConfig => $config->addHandlerRegistry('404', ['1' => ArrayObject::class]),
            static fn (Container $container): object => $container->get('404')->get('1'),
            new ArrayObject(),
        ];
        yield 'tag' => [
            static fn (GacelaConfig $config): GacelaConfig => $config->addLazy('page', $service)->tag('page', '404'),
            static fn (Container $container): array => iterator_to_array($container->tagged('404'), false),
            [$service()],
        ];
        yield 'extension' => [
            static fn (GacelaConfig $config): GacelaConfig => $config->addLazy('404', $service)->extendService(
                '404',
                static fn (ArrayObject $built): ArrayObject => new ArrayObject([...$built, 'extended']),
            ),
            $get,
            new ArrayObject(['service', 'extended']),
        ];
        yield 'external service' => [
            static function (GacelaConfig $config) use ($service): void {
                $config->addExternalService('404', $service());
                $config->addBinding('page', $config->getExternalService('404'));
            },
            static fn (Container $container): mixed => $container->get('page'),
            $service(),
        ];
        yield 'hook' => [
            static fn (GacelaConfig $config): GacelaConfig => $config->addLazy('404', $service)->afterResolving(
                '404',
                static function (ArrayObject $resolved): void {
                    $resolved->append('hooked');
                },
            ),
            $get,
            new ArrayObject(['service', 'hooked']),
        ];
    }

    /**
     * @param Closure(GacelaConfig, string, Closure): mixed $extend
     */
    #[DataProvider('extensionsOfAProviderId')]
    public function test_an_id_a_provider_registers_can_be_extended(Closure $extend, string $id, string $own): void
    {
        $declare = static fn (GacelaConfig $config): mixed => $extend(
            $config,
            $id,
            static fn (ArrayObject $service): ArrayObject => new ArrayObject([...$service, 'extended']),
        );

        $this->bootstrap($declare);
        self::assertSame([$own, 'extended'], (new PageFacade())->page($id)->getArrayCopy());

        $this->bootstrapFromTheFile($declare);
        self::assertSame([$own, 'extended'], (new PageFacade())->page($id)->getArrayCopy());
    }

    /**
     * @return iterable<string, array{Closure(GacelaConfig, string, Closure): mixed, string, string}>
     */
    public static function extensionsOfAProviderId(): iterable
    {
        $everywhere = static fn (GacelaConfig $config, string $id, Closure $extension): GacelaConfig => $config->extendService($id, $extension);
        $oneProvider = static fn (GacelaConfig $config, string $id, Closure $extension): GacelaConfig => $config->extendProviderService(PageProvider::class, $id, $extension);

        yield 'extendService() and set()' => [$everywhere, '500', 'set'];
        yield 'extendService() and #[Provides]' => [$everywhere, '501', 'provided'];
        yield 'extendProviderService() and set()' => [$oneProvider, '500', 'set'];
        yield 'extendProviderService() and #[Provides]' => [$oneProvider, '501', 'provided'];
    }

    /**
     * @param Closure(): Command $command
     */
    #[DataProvider('commandsThatReadIds')]
    public function test_a_command_that_reads_the_ids_does_not_stop(Closure $command): void
    {
        $this->bootstrapFromTheFile(static function (GacelaConfig $config): void {
            $config->addBinding('404', ArrayObject::class);
            $config->addLazy('405', static fn (): ArrayObject => new ArrayObject());
            $config->extendService('405', static fn (ArrayObject $service): ArrayObject => $service);
            $config->addHandlerRegistry(Countable::class, ['1' => ArrayObject::class]);
            $config->addHandlerRegistry('408', ['1' => ArrayObject::class]);
        });
        $tester = new CommandTester($command());
        $tester->execute([]);

        self::assertStringNotContainsString('must be of type', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{Closure(): Command}>
     */
    public static function commandsThatReadIds(): iterable
    {
        yield 'doctor' => [static fn (): Command => new DoctorCommand()];
        yield 'validate:config' => [static fn (): Command => new ValidateConfigCommand()];
    }

    public function test_a_missing_service_is_compared_with_numeric_ids(): void
    {
        $this->bootstrap(static fn (GacelaConfig $config): GacelaConfig => $config->addBinding('404', ArrayObject::class));

        $this->expectException(ServiceNotFoundException::class);
        $this->expectExceptionMessage('404');

        Gacela::getRequired('405');
    }

    public function test_a_contextual_binding_can_need_a_numeric_id(): void
    {
        $container = $this->bootstrap(static function (GacelaConfig $config): void {
            $config->when(ArrayObject::class)->needs('404')->give('page');
        });

        self::assertInstanceOf(ArrayObject::class, $container->get(ArrayObject::class));
    }

    public function test_an_alias_loop_names_numeric_ids(): void
    {
        $this->expectException(AliasLoopException::class);
        $this->expectExceptionMessage('1 -> 2 -> 1');

        $this->bootstrap(static fn (GacelaConfig $config): GacelaConfig => $config->addAlias('1', '2')->addAlias('2', '1'));
    }

    /**
     * Merging two sources renumbered the keys, so `404` came back as `0`.
     *
     * @param Closure(GacelaConfig, string): mixed $declare
     * @param Closure(SetupGacela): array<array-key, mixed> $read
     */
    #[DataProvider('mergedMaps')]
    public function test_merging_two_sources_keeps_the_ids(Closure $declare, Closure $read): void
    {
        $setup = SetupGacela::fromCallable(static fn (GacelaConfig $config): mixed => $declare($config, '404'));
        $setup->merge(SetupGacela::fromCallable(static fn (GacelaConfig $config): mixed => $declare($config, '405')));

        self::assertSame([404, 405], array_keys($read($setup)));
    }

    /**
     * @return iterable<string, array{Closure(GacelaConfig, string): mixed, Closure(SetupGacela): array<array-key, mixed>}>
     */
    public static function mergedMaps(): iterable
    {
        $service = static fn (): ArrayObject => new ArrayObject();

        yield 'factories' => [static fn (GacelaConfig $config, string $id): GacelaConfig => $config->addFactory($id, $service), static fn (SetupGacela $setup): array => $setup->getFactories()];
        yield 'protected services' => [static fn (GacelaConfig $config, string $id): GacelaConfig => $config->addProtected($id, $service), static fn (SetupGacela $setup): array => $setup->getProtectedServices()];
        yield 'aliases' => [static fn (GacelaConfig $config, string $id): GacelaConfig => $config->addAlias($id, 'page'), static fn (SetupGacela $setup): array => $setup->getAliases()];
        yield 'lazy services' => [static fn (GacelaConfig $config, string $id): GacelaConfig => $config->addLazy($id, $service), static fn (SetupGacela $setup): array => $setup->getLazyServices()];
        yield 'external services' => [static fn (GacelaConfig $config, string $id): GacelaConfig => $config->addExternalService($id, $service), static fn (SetupGacela $setup): array => $setup->externalServices()];
    }

    /**
     * @param Closure(GacelaConfig): mixed $declare
     */
    private function bootstrapFromTheFile(Closure $declare): Container
    {
        // A closure as well, so the two sources have to be merged.
        Declared::$byTheTest = $declare;
        Gacela::bootstrap(__DIR__ . '/NumericIdsFixture/FromFile', static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->addBinding('7', static fn (): ArrayObject => new ArrayObject(['from the closure']));
        });

        return Gacela::container();
    }

    /**
     * @param Closure(GacelaConfig): mixed $declare
     */
    private function bootstrap(Closure $declare): Container
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($declare): void {
            $config->resetInMemoryCache();
            $declare($config);
        });

        return Gacela::container();
    }
}
