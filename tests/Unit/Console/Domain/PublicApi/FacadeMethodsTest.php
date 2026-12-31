<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\PublicApi;

use Gacela\Console\Domain\PublicApi\FacadeMethods;
use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFacade;
use Gacela\Framework\ConfigResolverAwareTrait;
use Gacela\Framework\ServiceResolverAwareTrait;
use PHPUnit\Framework\TestCase;

use function count;

use const SORT_NUMERIC;

final class FacadeMethodsTest extends TestCase
{
    public function test_writes_each_method_as_it_is_called(): void
    {
        $facade = new class() extends AbstractFacade {
            public function plain(): void
            {
            }

            /**
             * @param array<string, int> $options
             */
            public function defaults(?string $name = null, array $options = ['a' => 1], int $sort = SORT_NUMERIC): string|int
            {
                return $name ?? $sort + count($options);
            }

            public function references(int &$count, string ...$names): bool
            {
                return ++$count > count($names);
            }

            public static function shared(): int
            {
                return 1;
            }

            protected function hidden(): void
            {
            }
        };

        self::assertSame([
            'plain(): void',
            "defaults(?string \$name = null, array \$options = ['a' => 1], int \$sort = SORT_NUMERIC): string|int",
            'references(int &$count, string ...$names): bool',
            'static shared(): int',
        ], FacadeMethods::signaturesOf($facade::class));
    }

    public function test_leaves_out_what_gacela_adds_to_every_facade(): void
    {
        $facade = new class() extends AbstractFacade {
            /** @use ConfigResolverAwareTrait<AbstractConfig> */
            use ConfigResolverAwareTrait;
            use ServiceResolverAwareTrait;

            public function __construct()
            {
            }
        };

        self::assertSame([], FacadeMethods::signaturesOf($facade::class));
    }
}
