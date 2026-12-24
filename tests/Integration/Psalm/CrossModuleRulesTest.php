<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm;

use function substr_count;

/**
 * Runs Psalm for real with the cross-module check turned on from plugin config.
 *
 * Both halves are on together, because they are halves of one thing: one matches
 * the module names a source writes, the other resolves the receivers it does not.
 */
final class CrossModuleRulesTest extends PsalmFixtureTestCase
{
    public function test_a_reference_that_names_another_module_is_reported(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());

        self::assertStringContainsString(
            'GacelaCrossModuleAccess: Class ' . CrossModuleFixture\User\NamesTheOtherModule::class,
            $this->errorsIn('NamesTheOtherModule.php'),
        );
    }

    /**
     * Psalm fires no class hook for a trait. Reported once, in the trait's own
     * file, however many classes use it.
     */
    public function test_a_reference_written_in_a_trait_is_reported_once(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());

        self::assertSame(1, substr_count(
            $this->analyseFixture(),
            'GacelaCrossModuleAccess: Class ' . __NAMESPACE__ . '\CrossModuleFixture\User\NamesTheOtherModuleInATrait',
        ));
        self::assertNotSame('', $this->errorsIn('NamesTheOtherModuleInATrait.php'));
    }

    public function test_a_suppression_on_the_trait_is_honoured(): void
    {
        $errors = $this->analyseFixture();

        $this->skipIfPsalmCannotRun($errors);
        self::assertStringContainsString('NamesTheOtherModuleInATrait', $errors);
        self::assertSame('', $this->errorsIn('SuppressedTrait.php'));
    }

    /**
     * The headline case: `ShopService` appears once, in the constructor, so the
     * name-matching half sees no crossing at the call site at all.
     */
    public function test_a_call_on_an_injected_dependency_is_reported(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());

        self::assertStringContainsString(
            'GacelaCrossModuleMethodCall: Class ' . CrossModuleFixture\User\CallsTheOtherModule::class,
            $this->errorsIn('CallsTheOtherModule.php'),
        );
    }

    public function test_each_property_of_the_other_module_is_reported_once(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());
        $errors = $this->errorsIn('TouchesPropertiesOfTheOtherModule.php');

        self::assertSame(5, substr_count(
            $errors,
            'GacelaCrossModulePropertyAccess: Class ' . CrossModuleFixture\User\TouchesPropertiesOfTheOtherModule::class,
        ), $errors);
    }

    public function test_going_through_the_facade_is_silent(): void
    {
        $errors = $this->analyseFixture();
        $this->skipIfPsalmCannotRun($errors);

        self::assertStringContainsString('GacelaCrossModule', $errors, 'precondition: the check ran at all');
        self::assertSame('', $this->errorsIn('FacadeConsumer.php'));
    }

    public function test_an_allowlisted_shared_kernel_is_silent(): void
    {
        $errors = $this->analyseFixture();
        $this->skipIfPsalmCannotRun($errors);

        self::assertStringContainsString('GacelaCrossModule', $errors, 'precondition: the check ran at all');
        self::assertSame('', $this->errorsIn('UsesTheSharedKernel.php'));
    }

    /**
     * A module throws its own exception type and a neighbour catches it and
     * asks for `getMessage()`. Exempt by default on both hosts, or every
     * `catch` of a typed exception is a finding.
     */
    public function test_a_call_on_a_caught_exception_is_silent(): void
    {
        $errors = $this->analyseFixture();
        $this->skipIfPsalmCannotRun($errors);

        self::assertStringContainsString('GacelaCrossModule', $errors, 'precondition: the check ran at all');
        self::assertSame('', $this->errorsIn('CatchesTheOtherModulesException.php'));
    }

    /**
     * The `<ignoreReceiver>` half, through a real Psalm run: the same call is
     * reported when the receiver is not named, which is what
     * `UsesANamespaceStartingWithShared.php` proves for the other list.
     */
    public function test_a_call_on_an_ignored_receiver_is_silent(): void
    {
        $errors = $this->analyseFixture();
        $this->skipIfPsalmCannotRun($errors);

        self::assertStringContainsString('GacelaCrossModule', $errors, 'precondition: the check ran at all');
        self::assertSame('', $this->errorsIn('CallsAnIgnoredReceiver.php'));
    }

    /**
     * `Shared` is a raw-string prefix of `SharedFoo` but not a namespace
     * boundary. Matching on the prefix would silently exempt every module whose
     * name merely starts with an allowlisted one.
     */
    public function test_a_namespace_starting_with_a_shared_one_is_still_reported(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());

        self::assertStringContainsString(
            'GacelaCrossModuleMethodCall',
            $this->errorsIn('UsesANamespaceStartingWithShared.php'),
        );
    }

    public function test_reports_all_named_reference_positions(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());
        $errors = $this->errorsIn('NamedReferences.php');

        foreach (['ReferenceBase', 'ReferenceContract', 'ReferenceTrait', 'ReferenceMarker', 'ShopException', 'ReferenceThing'] as $name) {
            self::assertStringContainsString(
                'references ' . __NAMESPACE__ . '\\CrossModuleFixture\\Shop\\Domain\\' . $name . ' from another module',
                $errors,
            );
        }
    }

    protected static function configPath(): string
    {
        return __DIR__ . '/CrossModuleFixture/psalm-cross-module-fixture.xml';
    }
}
