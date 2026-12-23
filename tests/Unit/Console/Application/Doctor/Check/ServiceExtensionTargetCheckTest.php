<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\Check\ServiceExtensionTargetCheck;
use Gacela\Console\Application\Doctor\CheckStatus;
use Gacela\Console\Domain\AllAppModules\AppModule;
use GacelaTest\Unit\Console\Application\Doctor\Check\Fixtures\BindOnlyProvider;
use GacelaTest\Unit\Console\Application\Doctor\Check\Fixtures\SetProvider;
use GacelaTest\Unit\Console\Application\Doctor\Check\Fixtures\StubFacade;
use GacelaTest\Unit\Console\Application\Doctor\Check\Fixtures\ThrowingProvider;
use PHPUnit\Framework\TestCase;

final class ServiceExtensionTargetCheckTest extends TestCase
{
    public function test_no_extensions_is_ok(): void
    {
        $result = (new ServiceExtensionTargetCheck([], [], []))->run();

        self::assertSame(CheckStatus::Ok, $result->status);
        self::assertContains('no service extensions registered', $result->details);
    }

    public function test_an_id_a_provider_sets_is_matched(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class)],
            [SetProvider::ID],
            [],
        );

        self::assertSame(CheckStatus::Ok, $check->run()->status);
    }

    public function test_a_mistyped_id_warns_naming_the_id(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class)],
            ['knwon.id'],
            [],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString('knwon.id', $result->details[0]);
    }

    public function test_an_id_the_app_container_provides_is_matched(): void
    {
        $check = new ServiceExtensionTargetCheck([], ['app.id'], ['app.id']);

        self::assertSame(CheckStatus::Ok, $check->run()->status);
    }

    /**
     * The module scope skips an extension on any id the application container
     * already provides, so the module keeps its Provider's unextended value.
     */
    public function test_an_extended_id_registered_by_the_app_and_a_provider_warns_naming_both(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class)],
            [SetProvider::ID],
            [SetProvider::ID],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertCount(1, $result->details);
        self::assertStringContainsString(SetProvider::ID, $result->details[0]);
        self::assertStringContainsString(SetProvider::class, $result->details[0]);
    }

    public function test_an_extended_id_two_providers_set_and_the_app_does_not_is_ok(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class), $this->module(SetProvider::class)],
            [SetProvider::ID],
            [],
        );

        self::assertSame(CheckStatus::Ok, $check->run()->status);
    }

    public function test_an_id_the_app_and_a_provider_both_register_without_an_extension_is_ok(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class)],
            ['app.id'],
            ['app.id', SetProvider::ID],
        );

        self::assertSame(CheckStatus::Ok, $check->run()->status);
    }

    /**
     * The queue only drains through `set()`. A singleton() registration is
     * real, but an extension on its id still silently never applies -- the
     * check must warn, which it does by reading `getRegisteredServices()`
     * (the drain's own store) rather than the broader `provides()`.
     */
    public function test_an_id_registered_only_through_singleton_warns(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(BindOnlyProvider::class)],
            [BindOnlyProvider::SINGLETON_ID],
            [],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString(BindOnlyProvider::SINGLETON_ID, $result->details[0]);
    }

    public function test_a_module_without_a_provider_is_skipped(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(null)],
            ['some.id'],
            [],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        // Exactly the unmatched id: a skipped module must not add a
        // provider-failure line of its own.
        self::assertCount(1, $result->details);
        self::assertStringContainsString('some.id', $result->details[0]);
    }

    /**
     * The providerless module comes first on purpose: skipping it must not
     * abandon the modules after it.
     */
    public function test_a_module_without_a_provider_does_not_end_the_walk(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(null), $this->module(SetProvider::class)],
            [SetProvider::ID],
            [],
        );

        self::assertSame(CheckStatus::Ok, $check->run()->status);
    }

    public function test_a_provider_slot_holding_a_non_provider_class_is_skipped(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(StubFacade::class)],
            ['some.id'],
            [],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        // Exactly the unmatched id: the class is skipped, not run and crashed.
        self::assertCount(1, $result->details);
        self::assertStringContainsString('some.id', $result->details[0]);
    }

    /**
     * A Provider that cannot run outside its deployment must not crash the
     * diagnosis of every other one.
     */
    public function test_a_throwing_provider_is_reported_and_the_rest_still_diagnosed(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(ThrowingProvider::class), $this->module(SetProvider::class)],
            [SetProvider::ID],
            [],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString(ThrowingProvider::class, $result->details[0]);
        self::assertStringContainsString('this provider needs a database', $result->details[0]);
    }

    /**
     * `extendProviderService()` names the Provider, so the miss is sharper
     * than the app-wide one: not "nobody set this id" but "the Provider you
     * named does not". Its own docblock promised `doctor` reported this, and
     * only app-wide ids were ever passed to this check.
     */
    public function test_a_provider_scoped_id_the_named_provider_sets_is_matched(): void
    {
        $check = new ServiceExtensionTargetCheck([], [], [], [SetProvider::class => [SetProvider::ID]]);

        self::assertSame(CheckStatus::Ok, $check->run()->status);
    }

    /**
     * The matched id comes first on purpose: skipping it must not abandon the
     * ids after it, and with the unmatched one first the skip's `continue` and
     * `break` are indistinguishable.
     */
    public function test_a_matched_provider_scoped_id_does_not_end_the_walk(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [],
            [],
            [],
            [SetProvider::class => [SetProvider::ID, 'knwon.id']],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString('knwon.id', $result->details[0]);
    }

    public function test_a_provider_scoped_id_the_named_provider_never_sets_warns(): void
    {
        $check = new ServiceExtensionTargetCheck([], [], [], [SetProvider::class => ['knwon.id']]);

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString('knwon.id', $result->details[0]);
        self::assertStringContainsString(SetProvider::class, $result->details[0]);
    }

    /**
     * The case the app-wide check cannot express: the id is real and some
     * other Provider registers it, but not the one named -- so the extension
     * still never applies.
     */
    public function test_an_id_registered_only_by_another_provider_warns(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class)],
            [],
            [],
            [BindOnlyProvider::class => [SetProvider::ID]],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString(BindOnlyProvider::class, $result->details[0]);
    }

    /**
     * A provider slot holding a class that is not a Provider is skipped rather
     * than instantiated and run.
     */
    public function test_a_provider_scoped_id_on_a_non_provider_class_is_skipped(): void
    {
        $check = new ServiceExtensionTargetCheck([], [], [], [StubFacade::class => ['some.id']]);

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        // Exactly the unmatched id: the class is skipped, not run and crashed.
        self::assertCount(1, $result->details);
    }

    public function test_the_passing_message_counts_both_kinds_of_extension(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [],
            ['app.id'],
            ['app.id'],
            [SetProvider::class => [SetProvider::ID]],
        );

        self::assertContains('2 extension id(s) matched', $check->run()->details);
    }

    /**
     * A binding stores nothing to extend, and it also makes every module scope
     * skip the extension, so a Provider that sets the id does not help.
     */
    public function test_an_extended_id_that_is_only_bound_warns_even_when_a_provider_sets_it(): void
    {
        $check = new ServiceExtensionTargetCheck(
            [$this->module(SetProvider::class)],
            [SetProvider::ID, 'lazy.id'],
            ['lazy.id'],
            appBindingIds: [SetProvider::ID, 'lazy.id', 'unrelated.id'],
        );

        $result = $check->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertCount(1, $result->details);
        self::assertStringContainsString("'" . SetProvider::ID . "' is extended and bound with addBinding()", $result->details[0]);
    }

    /**
     * @param class-string|null $providerClass
     */
    private function module(?string $providerClass): AppModule
    {
        return new AppModule(
            'App\TestModule',
            'TestModule',
            StubFacade::class,
            null,
            null,
            $providerClass,
        );
    }
}
