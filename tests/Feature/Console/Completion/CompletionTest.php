<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\Completion;

use Gacela\Console\Infrastructure\ConsoleBootstrap;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandCompletionTester;

final class CompletionTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../DebugModule/Fixtures';

    private const string CHECKOUT = 'GacelaTest/Feature/Console/DebugModule/Fixtures/CheckoutModule';

    protected function setUp(): void
    {
        Gacela::bootstrap(self::FIXTURES, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->addAppConfigKeyValue('shop.limit', 5);
        });
    }

    /**
     * @param list<string> $typed
     */
    #[DataProvider('completionProvider')]
    public function test_offers_the_value(string $command, array $typed, string $expected): void
    {
        self::assertContains($expected, $this->complete($command, $typed));
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function completionProvider(): iterable
    {
        yield 'debug:module' => ['debug:module', [''], self::CHECKOUT];
        yield 'debug:modules' => ['debug:modules', [''], self::CHECKOUT];
        yield 'debug:graph' => ['debug:graph', [''], self::CHECKOUT];
        yield 'list:modules' => ['list:modules', [''], self::CHECKOUT];
        yield 'doctor' => ['doctor', [''], self::CHECKOUT];
        yield 'debug:config' => ['debug:config', [''], 'shop.limit'];
        yield 'make:file kinds' => ['make:file', ['App/Shop', ''], 'Provider'];
        yield 'make:module --template' => ['make:module', ['--template', ''], 'service'];
        yield 'stubs:publish --template' => ['stubs:publish', ['--template', ''], 'basic'];
    }

    /**
     * @param list<string> $typed
     *
     * @return list<string>
     */
    private function complete(string $command, array $typed): array
    {
        $tester = new CommandCompletionTester((new ConsoleBootstrap())->find($command));

        return $tester->complete($typed);
    }
}
