<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\Rules;

use Gacela\PHPStan\Rules\CrossModuleViaFacadeRule;
use InvalidArgumentException;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function sprintf;

/**
 * @extends RuleTestCase<CrossModuleViaFacadeRule>
 */
final class CrossModuleViaFacadeRuleTest extends RuleTestCase
{
    private const ROOT = 'GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule';

    private string $rootNamespace = self::ROOT;

    private int $modulePathSegments = 1;

    /** @var list<string> */
    private array $sharedNamespaces = [];

    private ?Rule $rule = null;

    #[DataProvider('rootSpellings')]
    public function test_root_spellings_preserve_phpstan_findings(string $root): void
    {
        $this->rootNamespace = $root;
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/BadNewFactory.php'],
            [[
                'Class GacelaTest\\Unit\\PHPStan\\Rules\\Fixture\\CrossModule\\User\\BadNewFactory references GacelaTest\\Unit\\PHPStan\\Rules\\Fixture\\CrossModule\\Shop\\Domain\\ShopService from another module (GacelaTest\\Unit\\PHPStan\\Rules\\Fixture\\CrossModule\\Shop). Cross-module access must go through a Facade.',
                9,
                $this->expectedTip(self::ROOT . '\\Shop'),
            ]],
        );
    }

    /**
     * PHPStan hands a class over without the body of its traits, so a `new`
     * moved into a trait was no longer reported.
     */
    public function test_a_reference_written_in_a_trait_is_reported_as_the_trait(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/NamesInATrait.php', __DIR__ . '/Fixture/CrossModule/User/UsesATraitFactory.php'],
            [[
                sprintf('Class %1$s\User\NamesInATrait references %1$s\Shop\Domain\ShopService from another module (%1$s\Shop). Cross-module access must go through a Facade.', self::ROOT),
                9,
                $this->expectedTip(self::ROOT . '\\Shop'),
            ]],
        );
    }

    public function test_a_separator_only_root_fails_when_phpstan_builds_the_rule(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('rootNamespace must name a namespace');

        new CrossModuleViaFacadeRule('\\');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rootSpellings(): iterable
    {
        yield 'leading separator' => ['\\' . self::ROOT];
        yield 'trailing separator' => [self::ROOT . '\\'];
        yield 'other case' => [strtolower(self::ROOT)];
    }

    public function test_reports_cross_module_new_of_non_facade(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/BadNewFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\BadNewFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_allows_cross_module_facade_reference(): void
    {
        $this->analyse([__DIR__ . '/Fixture/CrossModule/User/FacadeFactory.php'], []);
    }

    public function test_allows_same_module_reference(): void
    {
        $this->analyse([__DIR__ . '/Fixture/CrossModule/User/SameModuleFactory.php'], []);
    }

    public function test_ignores_classes_outside_root_namespace(): void
    {
        $this->analyse([__DIR__ . '/Fixture/CrossModule/User/OutsideRootFactory.php'], []);
    }

    public function test_skips_when_current_class_is_outside_root_namespace(): void
    {
        $this->analyse([__DIR__ . '/Fixture/CrossModuleOutsideRoot/SomeFactory.php'], []);
    }

    public function test_reports_static_call_into_another_module(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/StaticCallFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\StaticCallFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_reports_class_const_fetch_into_another_module(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/ClassConstFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\ClassConstFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_deduplicates_repeated_violations(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/DuplicateFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\DuplicateFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_respects_module_path_segments_setting(): void
    {
        $this->modulePathSegments = 2;

        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/Admin/User/AdminUserFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Admin\User\AdminUserFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Admin\Shop\AdminShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Admin\Shop). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Admin\Shop'),
                ],
            ],
        );
    }

    public function test_same_first_segment_is_same_module_when_depth_is_one(): void
    {
        $this->analyse([__DIR__ . '/Fixture/CrossModule/Admin/User/AdminUserFactory.php'], []);
    }

    public function test_ignores_references_with_no_module_depth(): void
    {
        $this->analyse([__DIR__ . '/Fixture/CrossModule/User/NoDepthRefFactory.php'], []);
    }

    public function test_skips_every_allowed_reference_kind_and_reports_each_distinct_violation(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/MixedOrderFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\MixedOrderFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopRepository from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    15,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\MixedOrderFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    15,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\MixedOrderFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopWriter from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    15,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_reports_shared_namespace_reference_when_not_allowlisted(): void
    {
        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/SharedKernelFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\SharedKernelFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared\Clock from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared'),
                ],
            ],
        );
    }

    public function test_allows_reference_into_a_shared_namespace(): void
    {
        $this->sharedNamespaces = [self::ROOT . '\Shared'];

        $this->analyse([__DIR__ . '/Fixture/CrossModule/User/SharedKernelFactory.php'], []);
    }

    public function test_shared_namespace_must_match_a_namespace_boundary(): void
    {
        // "Shar" is a prefix of "Shared" but not a namespace boundary:
        // the reference must still be reported.
        $this->sharedNamespaces = [self::ROOT . '\Shar'];

        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/SharedKernelFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\SharedKernelFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared\Clock from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shared'),
                ],
            ],
        );
    }

    public function test_still_reports_a_violation_after_an_allowed_shared_reference(): void
    {
        $this->sharedNamespaces = [self::ROOT . '\Shared'];

        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/SharedThenBadFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\SharedThenBadFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    10,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_class_inside_a_shared_namespace_is_not_itself_checked(): void
    {
        $this->sharedNamespaces = [self::ROOT . '\Shared'];

        $this->analyse([__DIR__ . '/Fixture/CrossModule/Shared/UsesOtherModule.php'], []);
    }

    /**
     * Registered with nothing but the root namespace -- the shape the docs show
     * for a project that keeps its modules one segment down.
     */
    public function test_the_optional_arguments_may_be_left_out(): void
    {
        $this->rule = new CrossModuleViaFacadeRule(self::ROOT);

        $this->analyse(
            [__DIR__ . '/Fixture/CrossModule/User/BadNewFactory.php'],
            [
                [
                    'Class GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\User\BadNewFactory references GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop\Domain\ShopService from another module (GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop). Cross-module access must go through a Facade.',
                    9,
                    $this->expectedTip('GacelaTest\Unit\PHPStan\Rules\Fixture\CrossModule\Shop'),
                ],
            ],
        );
    }

    public function test_reports_all_named_reference_positions(): void
    {
        $expected = [];
        foreach (['ReferenceBase', 'ReferenceContract', 'ReferenceTrait', 'ReferenceMarker', 'ShopException', 'ReferenceThing'] as $name) {
            $expected[] = [
                sprintf('Class %s\\User\\NamedReferences references %s\\Shop\\Domain\\%s from another module (%s\\Shop). Cross-module access must go through a Facade.', self::ROOT, self::ROOT, $name, self::ROOT),
                14,
                $this->expectedTip(self::ROOT . '\\Shop'),
            ];
        }

        $this->analyse([__DIR__ . '/Fixture/CrossModule/User/NamedReferences.php'], $expected);
    }

    protected function getRule(): Rule
    {
        return $this->rule ??= new CrossModuleViaFacadeRule(
            $this->rootNamespace,
            $this->modulePathSegments,
            $this->sharedNamespaces,
        );
    }

    private function expectedTip(string $module): string
    {
        return sprintf('Reach %s through its Facade.', $module);
    }
}
