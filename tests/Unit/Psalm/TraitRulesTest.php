<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Psalm;

use Gacela\Psalm\TraitRules;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_map;

final class TraitRulesTest extends TestCase
{
    public function test_it_finds_the_traits_of_a_file_by_their_full_name(): void
    {
        self::assertSame(['App\One\First', 'App\One\Second', 'App\Two\Third'], array_keys($this->traits(
            '<?php namespace App\One { trait First {} class Skipped {} trait Second {} } namespace App\Two { trait Third {} }',
        )));
        self::assertSame(['Bare'], array_keys($this->traits('<?php trait Bare {}')));
    }

    public function test_it_reads_the_suppressions_of_each_trait(): void
    {
        $traits = $this->traits(<<<'PHP'
            <?php
            /** @psalm-suppress GacelaCrossModuleAccess */
            trait One {}
            /**
             * @psalm-suppress GacelaCrossModuleAccess, MixedAssignment the reason
             * @psalm-suppress GacelaDeclaredModuleDependency
             */
            trait Many {}
            trait None {}
            PHP);

        self::assertSame([
            'One' => ['GacelaCrossModuleAccess'],
            'Many' => ['GacelaCrossModuleAccess', 'MixedAssignment', 'GacelaDeclaredModuleDependency'],
            'None' => [],
        ], array_map(TraitRules::suppressedOn(...), $traits));
    }

    /**
     * @return array<string, \PhpParser\Node\Stmt\Trait_>
     */
    private function traits(string $source): array
    {
        return TraitRules::traitsIn((new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? []);
    }
}
