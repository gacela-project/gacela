<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Bootstrap\ResetFromGacelaFile;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Event\Bootstrap\GacelaBootstrapStartedEvent;
use Gacela\Framework\Gacela;
use GacelaTest\Integration\Framework\Bootstrap\ResetFromGacelaFile\Counted\Runs;
use GacelaTest\Integration\Framework\Bootstrap\ResetFromGacelaFile\Library\Pay\PayFacade;
use PHPUnit\Framework\TestCase;

/**
 * `resetInMemoryCache()` written in `gacela.php` holds when the bootstrap
 * also gets a closure, though that file is merged only after the closure.
 */
final class ResetFromGacelaFileTest extends TestCase
{
    public function test_a_second_bootstrap_resolves_with_its_own_project_namespaces(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
        });
        self::assertSame('library', (new PayFacade())->who());

        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
            $config->setProjectNamespaces([__NAMESPACE__ . '\\App']);
        });
        self::assertSame('app override', (new PayFacade())->who());
    }

    /**
     * A file can do more than configure: open a connection, write a log line.
     */
    public function test_the_file_that_asks_for_the_reset_runs_once(): void
    {
        Runs::$sources = [];
        Gacela::bootstrap(__DIR__ . '/Counted');

        self::assertSame(['gacela.php'], Runs::$sources);
        self::assertSame('read', Config::getInstance()->get('from-file'));
    }

    public function test_a_closure_runs_once_beside_a_file_that_asks_for_the_reset(): void
    {
        Runs::$sources = [];
        $started = 0;
        Gacela::bootstrap(__DIR__ . '/Counted', static function (GacelaConfig $config) use (&$started): void {
            Runs::$sources[] = 'closure';
            $config->addAppConfigKeyValue('from-closure', 'kept');
            $config->registerSpecificListener(GacelaBootstrapStartedEvent::class, static function () use (&$started): void {
                ++$started;
            });
        });

        self::assertSame(['closure', 'gacela.php'], Runs::$sources);
        self::assertSame('kept', Config::getInstance()->get('from-closure'));
        self::assertSame('read', Config::getInstance()->get('from-file'));
        self::assertSame(1, $started);
    }
}
