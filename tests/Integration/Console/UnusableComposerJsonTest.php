<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Console;

use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\ConsoleException;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

final class UnusableComposerJsonTest extends TestCase
{
    private string $appRoot = '';

    protected function setUp(): void
    {
        $this->appRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-composer-' . bin2hex(random_bytes(6));
        mkdir($this->appRoot);
        Gacela::bootstrap($this->appRoot, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
        });
    }

    protected function tearDown(): void
    {
        unlink($this->appRoot . DIRECTORY_SEPARATOR . 'composer.json');
        rmdir($this->appRoot);
        Gacela::resetCache();
    }

    #[DataProvider('unusableManifests')]
    public function test_the_message_says_what_is_wrong(string $json, string $reason): void
    {
        file_put_contents($this->appRoot . DIRECTORY_SEPARATOR . 'composer.json', $json);

        $this->expectException(ConsoleException::class);
        $this->expectExceptionMessage('composer.json cannot be used: ' . $reason);

        (new ConsoleFacade())->parseArguments('App/Blog');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableManifests(): iterable
    {
        yield 'broken json' => ['{', 'it is not valid JSON: '];
        yield 'a string' => ['"App"', 'it is not a JSON object.'];
        yield 'autoload is a string' => ['{"autoload":"src/"}', '"autoload" does not map namespaces'];
        yield 'psr-4 is a string' => ['{"autoload":{"psr-4":"src/"}}', '"autoload" does not map namespaces'];
        yield 'dev psr-4 is a string' => ['{"autoload-dev":{"psr-4":"tests/"}}', '"autoload-dev" does not map namespaces'];
    }
}
