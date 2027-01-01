<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules;

use Gacela\PHPStan\Rules\ServiceMapUnusedRule;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused\NeverCalls;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ServiceMapUnusedRule>
 */
final class ServiceMapUnusedRuleTest extends RuleTestCase
{
    private const FIXTURES = __DIR__ . '/../../StaticAnalysis/Rules/Fixture/ServiceMapUnused/';

    public function test_an_accessor_that_nothing_calls_is_reported(): void
    {
        $this->analyse(
            [self::FIXTURES . 'NeverCalls.php'],
            [[NeverCalls::class . ' declares getFacade() with #[ServiceMap] and never calls it', 10, 'Remove the attribute.']],
        );
    }

    public function test_an_accessor_that_a_parent_or_trait_calls_is_not_reported(): void
    {
        $this->analyse([self::FIXTURES . 'CalledByParent.php', self::FIXTURES . 'CalledByTrait.php'], []);
    }

    protected function getRule(): Rule
    {
        return new ServiceMapUnusedRule();
    }
}
