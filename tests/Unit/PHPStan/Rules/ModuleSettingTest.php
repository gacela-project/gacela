<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules;

use Gacela\PHPStan\Rules\CrossModuleMethodCallRule;
use Gacela\PHPStan\Rules\CrossModuleViaFacadeRule;
use Gacela\PHPStan\Rules\DeclaredModuleDependencyRule;
use Gacela\PHPStan\Rules\ModuleSetting;
use Gacela\PHPStan\Rules\RuleForNothing;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function sprintf;

/**
 * What each rule then reports is held by the configs that run PHPStan for real:
 * the reference application and `PublicApiFixture`.
 */
final class ModuleSettingTest extends TestCase
{
    private const OFF = [
        'rootNamespace' => null,
        'modulePathSegments' => 1,
        'sharedNamespaces' => [],
        'ignoreReceivers' => [],
        'publicApiSegments' => null,
        'rulesFile' => null,
    ];

    public function test_nothing_runs_until_the_namespace_is_set(): void
    {
        self::assertInstanceOf(RuleForNothing::class, ModuleSetting::writtenNames(self::OFF));
        self::assertInstanceOf(RuleForNothing::class, ModuleSetting::methodCalls(self::OFF));
        self::assertInstanceOf(RuleForNothing::class, ModuleSetting::declaredDependencies(self::OFF));
    }

    public function test_the_namespace_turns_both_halves_on(): void
    {
        $setting = ['rootNamespace' => 'App'] + self::OFF;

        self::assertInstanceOf(CrossModuleViaFacadeRule::class, ModuleSetting::writtenNames($setting));
        self::assertInstanceOf(CrossModuleMethodCallRule::class, ModuleSetting::methodCalls($setting));
        self::assertInstanceOf(RuleForNothing::class, ModuleSetting::declaredDependencies($setting));
    }

    public function test_the_declared_rules_need_their_file_too(): void
    {
        $setting = [
            'rootNamespace' => 'App',
            'rulesFile' => __DIR__ . '/../../../Integration/ModuleRulesFixture/module-rules.json',
        ] + self::OFF;

        self::assertInstanceOf(DeclaredModuleDependencyRule::class, ModuleSetting::declaredDependencies($setting));
    }

    /**
     * It would read as a green check that checks nothing.
     */
    #[TestWith(['modulePathSegments', 2])]
    #[TestWith(['sharedNamespaces', ['App\\Shared']])]
    #[TestWith(['ignoreReceivers', ['App\\Shared\\Money']])]
    #[TestWith(['publicApiSegments', []])]
    #[TestWith(['rulesFile', 'module-rules.json'])]
    public function test_a_setting_without_the_namespace_is_refused(string $key, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('parameters.gacela.modules has %s and no rootNamespace', $key));

        ModuleSetting::writtenNames([$key => $value] + self::OFF);
    }
}
