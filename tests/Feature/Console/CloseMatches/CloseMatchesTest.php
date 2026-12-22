<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\CloseMatches;

use Gacela\Console\Infrastructure\ConsoleBootstrap;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CloseMatchesTest extends TestCase
{
    protected function setUp(): void
    {
        Gacela::bootstrap(__DIR__ . '/../DebugModule/Fixtures', static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->addAppConfigKeyValue('shop.limit', 5);
        });
    }

    #[DataProvider('mistypedProvider')]
    public function test_a_mistyped_filter_lists_what_it_resembles(string $command, string $typed, string $expected): void
    {
        self::assertStringContainsString($expected, $this->displayOf($command, $typed));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function mistypedProvider(): iterable
    {
        yield 'list:modules' => ['list:modules', 'ChekoutModule', "Did you mean?\n  - CheckoutModule"];
        yield 'debug:graph' => ['debug:graph', 'ChekoutModule', "Did you mean?\n  - CheckoutModule"];
        yield 'debug:modules indents it with the rest' => ['debug:modules', 'ChekoutModule', "  Did you mean?\n    - CheckoutModule"];
        yield 'doctor' => ['doctor', 'ChekoutModule', "Did you mean?\n  - CheckoutModule"];
        yield 'debug:config' => ['debug:config', 'shop.limitt', "Did you mean?\n  - shop.limit"];
    }

    #[DataProvider('unrelatedProvider')]
    public function test_a_filter_that_resembles_nothing_gets_no_suggestion(string $command): void
    {
        self::assertStringNotContainsString('Did you mean', $this->displayOf($command, 'zzz'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unrelatedProvider(): iterable
    {
        yield 'list:modules' => ['list:modules'];
        yield 'debug:graph' => ['debug:graph'];
        yield 'debug:modules' => ['debug:modules'];
        yield 'doctor' => ['doctor'];
        yield 'debug:config' => ['debug:config'];
    }

    private function displayOf(string $command, string $filter): string
    {
        $tester = new CommandTester((new ConsoleBootstrap())->find($command));
        $tester->execute(['filter' => $filter]);

        return $tester->getDisplay(true);
    }
}
