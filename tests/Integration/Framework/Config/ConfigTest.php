<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Config;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Config\ConfigFactory;
use Gacela\Framework\Exception\GacelaNotBootstrappedException;
use Gacela\Framework\Gacela;
use Gacela\Framework\Testing\ContainerFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function getcwd;
use function putenv;
use function sys_get_temp_dir;

final class ConfigTest extends TestCase
{
    use ContainerFixture;

    protected function setUp(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
        });
    }

    public function test_a_second_bootstrap_finds_a_config_file_added_since_the_first(): void
    {
        $root = $this->containerTempDir();
        $bootstrap = static fn () => Gacela::bootstrap($root, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
            $config->addAppConfig('*-settings.php');
        });

        file_put_contents($root . '/first-settings.php', '<?php return ["first" => 1];');
        $bootstrap();
        file_put_contents($root . '/second-settings.php', '<?php return ["second" => 2];');
        $bootstrap();

        self::assertSame(1, Config::getInstance()->get('first'));
        self::assertSame(2, Config::getInstance()->get('second'));

        $this->cleanupContainerTempDirs();
    }

    public function test_get_undefined_key(): void
    {
        $this->expectExceptionMessageMatches('/Could not find config key "undefined-key"/');
        Config::getInstance()->get('undefined-key');
    }

    public function test_get_default_value_from_undefined_key(): void
    {
        self::assertSame('default', Config::getInstance()->get('undefined-key', 'default'));
    }

    public function test_null_as_default_value_from_undefined_key(): void
    {
        self::assertNull(Config::getInstance()->get('undefined-key', null));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rootDirectories(): iterable
    {
        yield 'native root' => [DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR];
        yield 'POSIX root' => ['/', '/'];
        yield 'Windows drive root' => ['C:\\', 'C:\\'];
        yield 'Windows drive root with slash' => ['C:/', 'C:/'];
        yield 'empty fallback' => ['', getcwd() ?: ''];
        yield 'zero fallback' => ['0', getcwd() ?: ''];
        yield 'ordinary path' => [__DIR__, __DIR__];
        yield 'redundant trailing separators' => [__DIR__ . str_repeat(DIRECTORY_SEPARATOR, 3), __DIR__];
    }

    #[DataProvider('rootDirectories')]
    public function test_root_directory_normalization(string $root, string $expected): void
    {
        $config = Config::createWithSetup(new SetupGacela());
        $config->setAppRootDir($root);

        self::assertSame($expected, $config->getAppRootDir());
    }

    public function test_normalize_app_root_dir(): void
    {
        $config = Config::getInstance();
        $config->setAppRootDir(DIRECTORY_SEPARATOR . 'directory1');
        self::assertSame(DIRECTORY_SEPARATOR . 'directory1', $config->getAppRootDir());

        $config->setAppRootDir(DIRECTORY_SEPARATOR . 'directory2' . DIRECTORY_SEPARATOR);
        self::assertSame(DIRECTORY_SEPARATOR . 'directory2', $config->getAppRootDir());
    }

    /**
     * The way a project reaches an unbootstrapped Gacela first: every pillar
     * goes through here, so a `new SomeFacade()` before the bootstrap lands on
     * this and not on `Gacela::container()` or `Gacela::rootDir()`, which
     * already threw `GacelaNotBootstrappedException`.
     *
     * Asserting the type, not just a fragment of the text, is the point: code
     * catching that exception to degrade -- as `ConstructorInspector` and
     * `DependencyTreeInspector` do -- never caught the one thrown from here.
     */
    public function test_get_instance_throws_the_not_bootstrapped_exception(): void
    {
        Config::resetInstance();

        $this->expectException(GacelaNotBootstrappedException::class);
        $this->expectExceptionMessage(GacelaNotBootstrappedException::MESSAGE);

        Config::getInstance();
    }

    public function test_get_returns_value_set_via_app_config_key_value(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
            $config->addAppConfigKeyValue('my_config_key', 'my_config_value');
        });

        self::assertSame('my_config_value', Config::getInstance()->get('my_config_key'));
    }

    public function test_set_app_root_dir_falls_back_to_cwd_when_given_empty_string(): void
    {
        $config = Config::getInstance();

        $config->setAppRootDir('');

        self::assertSame(getcwd(), $config->getAppRootDir());
    }

    public function test_set_app_root_dir_falls_back_to_cwd_when_given_zero_string(): void
    {
        $config = Config::getInstance();

        $config->setAppRootDir('0');

        self::assertSame(getcwd(), $config->getAppRootDir());
    }

    public function test_get_cache_dir_strips_trailing_directory_separator(): void
    {
        // Bootstrap eagerly calls init() which memoises the cache dir, so we
        // drive Config directly here to observe the rtrim path on the first
        // and only call.
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, sys_get_temp_dir() . '/trailing-sep/'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir(sys_get_temp_dir());

        self::assertSame(sys_get_temp_dir() . '/trailing-sep', $config->getCacheDir());
    }

    public function test_get_cache_dir_leaves_absolute_path_inside_app_root_unchanged(): void
    {
        $appRoot = Config::getInstance()->getAppRootDir();

        Gacela::bootstrap($appRoot, static function (GacelaConfig $config) use ($appRoot): void {
            $config->setFileCache(true, $appRoot . DIRECTORY_SEPARATOR . 'custom-cache');
        });

        self::assertSame(
            $appRoot . DIRECTORY_SEPARATOR . 'custom-cache',
            Config::getInstance()->getCacheDir(),
        );
    }

    public function test_get_cache_dir_takes_the_app_root_itself_as_given(): void
    {
        $appRoot = DIRECTORY_SEPARATOR . 'app';
        foreach ([$appRoot, $appRoot . DIRECTORY_SEPARATOR] as $directory) {
            $setup = SetupGacela::fromGacelaConfig((new GacelaConfig())->enableFileCache($directory));
            $config = Config::createWithSetup($setup);
            $config->setAppRootDir($appRoot);

            self::assertSame($appRoot, $config->getCacheDir());
        }
    }

    public function test_get_cache_dir_prefixes_relative_path_with_app_root_and_separator(): void
    {
        $appRoot = Config::getInstance()->getAppRootDir();

        Gacela::bootstrap($appRoot, static function (GacelaConfig $config): void {
            $config->setFileCache(true, 'relative/cache/path');
        });

        self::assertSame(
            $appRoot . DIRECTORY_SEPARATOR . 'relative/cache/path',
            Config::getInstance()->getCacheDir(),
        );
    }

    public function test_get_cache_dir_is_resolved_once_and_memoized(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, '/memoized-cache'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir('/apps');

        $firstResolved = $config->getCacheDir();
        putenv('GACELA_CACHE_DIR=/env-override');

        try {
            self::assertSame('/apps/memoized-cache', $firstResolved);
            self::assertSame($firstResolved, $config->getCacheDir());
        } finally {
            putenv('GACELA_CACHE_DIR');
        }
    }

    /**
     * The memoization test above passes with a fixture that has no trailing
     * separator, so `rtrim()` is a no-op there and the two calls agree by
     * accident. With one, they did not: the trimmed value was returned but the
     * *un*-trimmed one was stored, so only the first caller saw a normalized
     * path and everyone after it got the raw one.
     *
     * Callers concatenate onto this, so the later ones built `dir//file`. Both
     * spellings open the same file, which is why nothing failed -- but they are
     * not the same string, and the doctor checks that branch on an empty cache
     * dir see a different value depending on who asked first.
     */
    public function test_get_cache_dir_is_normalized_on_every_call_not_only_the_first(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, '/trailing-sep-cache/'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir('/apps');

        self::assertSame('/apps/trailing-sep-cache', $config->getCacheDir());
        self::assertSame('/apps/trailing-sep-cache', $config->getCacheDir());
        self::assertSame('/apps/trailing-sep-cache', $config->getCacheDir());
    }

    public function test_get_cache_dir_returns_windows_style_absolute_path_unchanged(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, 'C:/winapp/cache'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir('/tmp/unused-root');

        self::assertSame('C:/winapp/cache', $config->getCacheDir());
    }

    public function test_get_cache_dir_does_not_collapse_sibling_prefix_into_app_root(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, '/apps-shared/custom-cache'),
        );
        $config = Config::createWithSetup($setup);
        // Set app root to '/apps' — sibling prefix of '/apps-shared/'.
        // Without the directory separator in the str_starts_with check,
        // '/apps-shared' would be mistakenly treated as inside '/apps' root.
        $config->setAppRootDir('/apps');

        self::assertSame('/apps/apps-shared/custom-cache', $config->getCacheDir());
    }

    public function test_get_cache_dir_strips_leading_separator_before_joining_relative_path(): void
    {
        // An input like `subdir/` with no absolute prefix is treated as relative,
        // concatenated as `$appRoot . DIRECTORY_SEPARATOR . ltrim(input, DS)`.
        $appRoot = Config::getInstance()->getAppRootDir();

        Gacela::bootstrap($appRoot, static function (GacelaConfig $config): void {
            $config->setFileCache(true, 'subdir');
        });

        self::assertSame(
            $appRoot . DIRECTORY_SEPARATOR . 'subdir',
            Config::getInstance()->getCacheDir(),
        );
    }

    public function test_get_cache_dir_treats_backslash_prefix_as_absolute(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, '\\win-style-cache'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir('/apps');

        self::assertSame('/apps\\win-style-cache', $config->getCacheDir());
    }

    public function test_get_cache_dir_keeps_backslash_joined_path_inside_app_root(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, '/apps\\custom-cache'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir('/apps');

        self::assertSame('/apps\\custom-cache', $config->getCacheDir());
    }

    public function test_get_cache_dir_ignores_windows_drive_embedded_mid_path(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())->setFileCache(true, '/data/C:/cache'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir('/apps');

        self::assertSame('/apps/data/C:/cache', $config->getCacheDir());
    }

    public function test_get_returns_every_value_when_multiple_keys_are_defined(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
            $config->addAppConfigKeyValue('multi-key-one', 'value-one');
            $config->addAppConfigKeyValue('multi-key-two', 'value-two');
        });

        self::assertSame('value-one', Config::getInstance()->get('multi-key-one'));
        self::assertSame('value-two', Config::getInstance()->get('multi-key-two'));
    }

    public function test_get_all_values_initializes_the_config_on_first_access(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())
                ->setFileCache(false)
                ->addAppConfigKeyValue('all-values-key', 'all-values-value'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir(__DIR__);

        self::assertSame('all-values-value', $config->getAllValues()['all-values-key'] ?? null);
    }

    public function test_get_factory_returns_cached_instance_across_calls(): void
    {
        $config = Config::getInstance();

        $factoryA = $config->getFactory();
        $factoryB = $config->getFactory();

        self::assertInstanceOf(ConfigFactory::class, $factoryA);
        self::assertSame($factoryA, $factoryB);
    }

    public function test_get_event_dispatcher_memoises_the_instance(): void
    {
        Config::resetInstance();
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
        });

        $a = Config::getEventDispatcher();
        $b = Config::getEventDispatcher();

        self::assertSame($a, $b, 'event dispatcher must be memoised on the class static');
    }

    public function test_get_self_initializes_lazy_when_never_bootstrapped_with_init(): void
    {
        Config::resetInstance();
        $setup = SetupGacela::fromGacelaConfig(
            (new GacelaConfig())
                ->setFileCache(false)
                ->addAppConfigKeyValue('lazy_key', 'lazy_value'),
        );
        $config = Config::createWithSetup($setup);
        $config->setAppRootDir(__DIR__);

        self::assertSame('lazy_value', $config->get('lazy_key'));
    }

    public function test_does_not_reinitialize_on_every_access_when_merged_config_is_empty(): void
    {
        $config = Config::getInstance();

        // First access initialises and builds the internal ConfigFactory.
        $config->getAllValues();

        $firstFactory = $config->getFactory();

        // A second access on an empty merged config must not re-run init(),
        // which nulls and rebuilds the ConfigFactory on every call.
        $config->getAllValues();

        self::assertSame($firstFactory, $config->getFactory());
    }
}
