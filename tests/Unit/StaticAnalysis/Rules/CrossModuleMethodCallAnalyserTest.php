<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\Rules;

use Error;
use Gacela\StaticAnalysis\PublicApiSurface;
use Gacela\StaticAnalysis\Rules\CrossModuleMethodCallAnalyser;
use Gacela\StaticAnalysis\Violation;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\BillingChildException;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\BillingContract;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\BillingException;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\BillingValueObject;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\PublishedInvoice;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\UnpublishedInvoiceDraft;
use PHPUnit\Framework\TestCase;

final class CrossModuleMethodCallAnalyserTest extends TestCase
{
    private const ROOT = 'App\Modules';

    private const CALLER = 'App\Modules\Checkout\CheckoutFactory';

    /** Real classes, for the exemptions matched by `is_a()` rather than by name. */
    private const FIXTURE_ROOT = 'GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule';

    private const FIXTURE_CALLER = self::FIXTURE_ROOT . '\Checkout\CheckoutFactory';

    public function test_an_unloadable_ignored_receiver_ignores_separators_and_case(): void
    {
        $analyser = new CrossModuleMethodCallAnalyser(self::ROOT, ignoreReceivers: ['\\app\\modules\\billing\\domain\\invoicerepository\\']);

        self::assertSame([], $analyser->analyse(self::CALLER, ['App\\Modules\\Billing\\Domain\\InvoiceRepository']));
    }

    public function test_a_receiver_whose_autoload_throws_is_reported(): void
    {
        $receiver = self::FIXTURE_ROOT . '\\Billing\\ThrowsOnLoad';
        $loader = static function (string $class) use ($receiver): void {
            if ($class === $receiver) {
                throw new Error('Missing optional dependency');
            }
        };
        spl_autoload_register($loader);

        try {
            self::assertCount(1, $this->analyseReal([$receiver]));
            self::assertSame([], $this->analyseReal([$receiver], [$receiver]));
            self::assertSame([], $this->analyseReal([$receiver], ['\\' . strtolower($receiver) . '\\']));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function test_a_call_on_another_modules_type_is_reported(): void
    {
        $violations = $this->analyse(['App\Modules\Billing\Domain\InvoiceRepository']);

        self::assertCount(1, $violations);
        self::assertSame(
            'Class App\Modules\Checkout\CheckoutFactory calls a method on App\Modules\Billing\Domain\InvoiceRepository from another module (App\Modules\Billing). Cross-module access must go through a Facade.',
            $violations[0]->message,
        );
        self::assertSame('gacela.crossModuleMethodCall', $violations[0]->identifier);
    }

    public function test_a_property_of_another_modules_type_is_reported_under_its_own_identifier(): void
    {
        $violations = (new CrossModuleMethodCallAnalyser(self::ROOT))
            ->analysePropertyAccess(self::CALLER, ['App\Modules\Billing\Domain\Invoice']);

        self::assertCount(1, $violations);
        self::assertSame(
            'Class App\Modules\Checkout\CheckoutFactory accesses a property of App\Modules\Billing\Domain\Invoice from another module (App\Modules\Billing). Cross-module access must go through a Facade.',
            $violations[0]->message,
        );
        self::assertSame('gacela.crossModulePropertyAccess', $violations[0]->identifier);
        self::assertSame(
            "Ask App\Modules\Billing's Facade for the value, or mark the class with #[PublicApi] if the module hands it out.",
            $violations[0]->tip,
        );
    }

    public function test_a_property_of_a_published_type_is_allowed(): void
    {
        $analyser = new CrossModuleMethodCallAnalyser(self::FIXTURE_ROOT);

        self::assertCount(1, $analyser->analysePropertyAccess(self::FIXTURE_CALLER, [UnpublishedInvoiceDraft::class]));
        self::assertSame([], $analyser->analysePropertyAccess(self::FIXTURE_CALLER, [PublishedInvoice::class]));
    }

    public function test_a_call_on_a_facade_is_allowed(): void
    {
        self::assertSame([], $this->analyse(['App\Modules\Billing\BillingFacade']));
    }

    /**
     * Consumers hold the interface rather than the Facade, which is the same
     * sanctioned crossing.
     */
    public function test_a_call_on_a_facade_interface_is_allowed(): void
    {
        self::assertSame([], $this->analyse(['App\Modules\Billing\BillingFacadeInterface']));
    }

    public function test_a_call_inside_the_same_module_is_allowed(): void
    {
        self::assertSame([], $this->analyse(['App\Modules\Checkout\Domain\Basket']));
    }

    public function test_a_call_on_a_type_outside_the_root_namespace_is_allowed(): void
    {
        self::assertSame([], $this->analyse(['Vendor\Library\Thing']));
    }

    /**
     * The host could not resolve the receiver. That is not evidence of a
     * violation, and guessing would turn the rule into noise.
     */
    public function test_an_unresolved_receiver_is_not_reported(): void
    {
        self::assertSame([], $this->analyse([]));
    }

    /**
     * A union receiver is several possible classes, and each is its own
     * crossing to justify.
     */
    public function test_every_class_a_union_receiver_can_be_is_checked(): void
    {
        $violations = $this->analyse([
            'App\Modules\Billing\Domain\InvoiceRepository',
            'App\Modules\Shipping\Domain\Labels',
        ]);

        self::assertCount(2, $violations);
    }

    public function test_a_union_reports_only_the_branches_that_cross(): void
    {
        $violations = $this->analyse([
            'App\Modules\Billing\BillingFacade',
            'App\Modules\Billing\Domain\InvoiceRepository',
        ]);

        self::assertCount(1, $violations);
    }

    /**
     * The skipped branch comes first here, so ending the scan instead of
     * continuing it would swallow the crossing behind it.
     */
    public function test_a_union_is_scanned_past_a_branch_in_no_module(): void
    {
        $violations = $this->analyse([
            'Vendor\Library\Thing',
            'App\Modules\Billing\Domain\InvoiceRepository',
        ]);

        self::assertCount(1, $violations);
    }

    public function test_a_call_on_a_shared_kernel_type_is_allowed(): void
    {
        self::assertSame(
            [],
            $this->analyse(['App\Modules\Shared\Clock'], sharedNamespaces: ['App\Modules\Shared']),
        );
    }

    /**
     * The exemption is namespace-boundary aware: on the raw prefix,
     * `App\Modules\Shared` would silently exempt `App\Modules\SharedFoo` too.
     */
    public function test_a_shared_namespace_does_not_exempt_a_namespace_that_starts_with_it(): void
    {
        self::assertCount(
            1,
            $this->analyse(['App\Modules\SharedFoo\Thing'], sharedNamespaces: ['App\Modules\Shared']),
        );
    }

    public function test_a_caller_inside_a_shared_namespace_is_not_checked(): void
    {
        self::assertSame(
            [],
            $this->analyse(
                ['App\Modules\Billing\Domain\InvoiceRepository'],
                caller: 'App\Modules\Shared\Clock',
                sharedNamespaces: ['App\Modules\Shared'],
            ),
        );
    }

    /**
     * A caller with no segment under the root belongs to no module, so there is
     * no boundary for it to be on one side of.
     */
    public function test_a_caller_outside_any_module_is_not_checked(): void
    {
        self::assertSame(
            [],
            $this->analyse(['App\Modules\Billing\Domain\InvoiceRepository'], caller: 'App\Modules\Loose'),
        );
    }

    /**
     * A module throws its own exception type and a neighbour catches it and
     * asks for `getMessage()`. That is reading, not collaborating: the boundary
     * a Facade protects is not crossed by it, and reporting it made every
     * `catch` of a typed exception a finding -- 24 of the 53 raised on
     * phel-lang.
     */
    public function test_a_call_on_an_exception_from_another_module_is_allowed(): void
    {
        self::assertSame([], $this->analyseReal([BillingException::class]));
    }

    /**
     * Matched by `is_a()` rather than by name, so a project's own exception
     * hierarchy is covered without naming every leaf.
     */
    public function test_a_call_on_an_exception_subclass_is_allowed(): void
    {
        self::assertSame([], $this->analyseReal([BillingChildException::class]));
    }

    public function test_a_call_on_a_named_receiver_is_allowed(): void
    {
        self::assertSame(
            [],
            $this->analyse(
                ['App\Modules\Billing\Domain\InvoiceRepository'],
                ignoreReceivers: ['App\Modules\Billing\Domain\InvoiceRepository'],
            ),
        );
    }

    /**
     * Naming an interface covers what implements it, which is the point: a
     * project names the contract once rather than every class behind it.
     */
    public function test_naming_an_interface_covers_what_implements_it(): void
    {
        self::assertSame(
            [],
            $this->analyseReal([BillingValueObject::class], [BillingContract::class]),
        );
    }

    /**
     * The exempt branch comes first here, so ending the scan instead of
     * continuing it would swallow the crossing behind it.
     */
    public function test_a_union_is_scanned_past_an_exempt_receiver(): void
    {
        self::assertCount(
            1,
            $this->analyse(
                [
                    'App\Modules\Billing\Domain\EmitterResult',
                    'App\Modules\Billing\Domain\InvoiceRepository',
                ],
                ignoreReceivers: ['App\Modules\Billing\Domain\EmitterResult'],
            ),
        );
    }

    /**
     * The precondition for every exemption above. The fixtures all sit one
     * segment under the fixture root, in a module the caller is not in, so a
     * green assertion up there means the exemption did it -- and not the fixture
     * living somewhere the boundary ignores anyway.
     */
    public function test_a_fixture_receiver_with_no_exemption_is_reported(): void
    {
        self::assertCount(1, $this->analyseReal([BillingValueObject::class]));
    }

    /**
     * An entry naming something the analysis cannot load still exempts itself.
     * `is_a()` answers false for an unloadable name, so the exact match is what
     * carries a receiver the host resolved but nothing can autoload.
     */
    public function test_an_ignored_receiver_that_does_not_exist_still_exempts_itself(): void
    {
        self::assertSame(
            [],
            $this->analyse(
                ['App\Modules\Billing\Domain\Gone'],
                ignoreReceivers: ['App\Modules\Billing\Domain\Gone'],
            ),
        );
    }

    public function test_a_receiver_not_on_the_list_is_still_reported(): void
    {
        self::assertCount(
            1,
            $this->analyse(
                ['App\Modules\Billing\Domain\InvoiceRepository'],
                ignoreReceivers: ['App\Modules\Billing\Domain\SomethingElse'],
            ),
        );
    }

    /**
     * The list is scanned past a non-match, or only the first entry would ever
     * exempt anything.
     */
    public function test_every_entry_on_the_list_is_considered(): void
    {
        self::assertSame(
            [],
            $this->analyse(
                ['App\Modules\Billing\Domain\InvoiceRepository'],
                ignoreReceivers: [
                    'App\Modules\Billing\Domain\SomethingElse',
                    'App\Modules\Billing\Domain\InvoiceRepository',
                ],
            ),
        );
    }

    /**
     * Left out, the depth is one segment under the root.
     */
    public function test_the_module_depth_defaults_to_one_segment(): void
    {
        $analyser = new CrossModuleMethodCallAnalyser(self::ROOT);

        self::assertCount(1, $analyser->analyse(self::CALLER, ['App\Modules\Billing\Domain\InvoiceRepository']));
    }

    /**
     * With two segments naming a module, `Billing\Invoicing` and `Billing\Ledger`
     * are different modules rather than one `Billing`.
     */
    public function test_the_module_depth_is_configurable(): void
    {
        $analyser = new CrossModuleMethodCallAnalyser(self::ROOT, 2);

        self::assertCount(
            1,
            $analyser->analyse('App\Modules\Billing\Invoicing\InvoiceFactory', ['App\Modules\Billing\Ledger\Entry']),
        );
    }

    /**
     * The module published it, so reading it is not a crossing to justify --
     * which is the whole point of a DTO leaving the module that built it.
     */
    public function test_a_call_on_a_published_receiver_is_allowed(): void
    {
        self::assertSame([], $this->analyseReal([PublishedInvoice::class]));
    }

    /**
     * The attribute answers on its own: a project that turns the namespace
     * convention off keeps the escape hatch for the odd class.
     */
    public function test_the_attribute_publishes_with_the_convention_turned_off(): void
    {
        self::assertSame([], $this->analyseReal([PublishedInvoice::class], publicApiSegments: []));
    }

    /**
     * Publishing a base class must not publish everything anyone extends from
     * it, or one annotation opens a module's whole hierarchy.
     */
    public function test_a_call_on_a_subclass_of_a_published_class_is_reported(): void
    {
        self::assertCount(1, $this->analyseReal([UnpublishedInvoiceDraft::class]));
    }

    public function test_a_call_on_a_class_in_a_published_sub_namespace_is_allowed(): void
    {
        self::assertSame([], $this->analyse(['App\Modules\Billing\Shared\Invoice']));
    }

    /**
     * Whole segments, never prefixes: `Event` publishing every module's
     * `EventHandler\` would export its internals on a naming coincidence.
     */
    public function test_a_call_on_a_namespace_that_merely_starts_with_a_published_one_is_reported(): void
    {
        self::assertCount(1, $this->analyse(['App\Modules\Billing\EventHandler\Invoices']));
    }

    public function test_the_published_sub_namespaces_are_configurable(): void
    {
        self::assertSame(
            [],
            $this->analyse(['App\Modules\Billing\Contract\Invoice'], publicApiSegments: ['Contract']),
        );
    }

    /**
     * An explicitly empty list turns the convention off, leaving only the
     * attribute -- the way a project that dislikes conventions opts out.
     */
    public function test_an_empty_segment_list_turns_the_convention_off(): void
    {
        self::assertCount(1, $this->analyse(['App\Modules\Billing\Shared\Invoice'], publicApiSegments: []));
    }

    /**
     * The published branch comes first, so ending the scan instead of
     * continuing it would swallow the crossing behind it.
     */
    public function test_a_union_is_scanned_past_a_published_receiver(): void
    {
        self::assertCount(1, $this->analyse([
            'App\Modules\Billing\Shared\Invoice',
            'App\Modules\Billing\Domain\InvoiceRepository',
        ]));
    }

    /**
     * @param list<string> $receiverClasses
     * @param list<string> $sharedNamespaces
     * @param list<string> $ignoreReceivers
     * @param list<string> $publicApiSegments
     *
     * @return list<Violation>
     */
    private function analyse(
        array $receiverClasses,
        string $caller = self::CALLER,
        array $sharedNamespaces = [],
        array $ignoreReceivers = [],
        array $publicApiSegments = PublicApiSurface::DEFAULT_SEGMENTS,
    ): array {
        $analyser = new CrossModuleMethodCallAnalyser(
            self::ROOT,
            1,
            $sharedNamespaces,
            $ignoreReceivers,
            $publicApiSegments,
        );

        return $analyser->analyse($caller, $receiverClasses);
    }

    /**
     * The same, rooted at the fixture namespace so the receivers are classes
     * that really load.
     *
     * @param list<string> $receiverClasses
     * @param list<string> $ignoreReceivers
     * @param list<string> $publicApiSegments
     *
     * @return list<Violation>
     */
    private function analyseReal(
        array $receiverClasses,
        array $ignoreReceivers = [],
        array $publicApiSegments = PublicApiSurface::DEFAULT_SEGMENTS,
    ): array {
        $analyser = new CrossModuleMethodCallAnalyser(
            self::FIXTURE_ROOT,
            1,
            [],
            $ignoreReceivers,
            $publicApiSegments,
        );

        return $analyser->analyse(self::FIXTURE_CALLER, $receiverClasses);
    }
}
