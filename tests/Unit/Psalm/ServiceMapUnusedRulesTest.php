<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Psalm;

use Gacela\Psalm\ServiceMapUnusedRules;
use Gacela\StaticAnalysis\Violation;
use GacelaTest\Unit\StaticAnalysis\Double\FakeAnalysedClass;
use GacelaTest\Unit\StaticAnalysis\Double\ParseSource;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused\NeverCalls;
use PHPUnit\Framework\TestCase;

final class ServiceMapUnusedRulesTest extends TestCase
{
    protected function tearDown(): void
    {
        ServiceMapUnusedRules::configure(false);
    }

    public function test_it_finds_nothing_until_it_is_turned_on(): void
    {
        ServiceMapUnusedRules::configure(false);
        self::assertSame([], $this->violations());

        ServiceMapUnusedRules::configure(true);
        self::assertSame('gacela.serviceMapUnused', $this->violations()[0]->identifier);
    }

    /**
     * @return list<Violation>
     */
    private function violations(): array
    {
        return ServiceMapUnusedRules::violationsIn(
            ParseSource::classInWithNameAttributes(
                '<?php #[\Gacela\Framework\ServiceResolver\ServiceMap("getFacade", X::class)] final class Any {}',
            ),
            new FakeAnalysedClass(NeverCalls::class),
        );
    }
}
