<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\StaticAnalysis\LoadedClass;
use Gacela\StaticAnalysis\ModuleBoundary;
use Gacela\StaticAnalysis\PublicApiSurface;
use Gacela\StaticAnalysis\ShortName;
use Gacela\StaticAnalysis\Violation;
use Throwable;

use function array_map;
use function sprintf;
use function str_ends_with;

/**
 * The boundary crossing {@see CrossModuleViaFacadeAnalyser} cannot see: a call on an
 * injected dependency, where the call site does not name the class.
 *
 * ```php
 * public function __construct(private readonly InvoiceRepository $invoices) {}
 *
 * public function createProcessor(): Processor
 * {
 *     return new Processor($this->invoices->findAll());  // App\Billing, unnamed here
 * }
 * ```
 *
 * The host resolves the receiver's classes and hands them in: PHPStan from
 * `Scope::getType()`, Psalm from its `NodeTypeProvider`.
 */
final class CrossModuleMethodCallAnalyser
{
    private readonly ModuleBoundary $boundary;

    /** @var list<string> */
    private readonly array $ignoreReceivers;

    /**
     * @param list<string> $sharedNamespaces  namespaces exempt from the boundary check
     * @param list<string> $ignoreReceivers   classes and interfaces a call may land on
     *                                        whatever module they belong to
     * @param list<string> $publicApiSegments sub-namespace names a module publishes;
     *                                        an empty list leaves `#[PublicApi]` as
     *                                        the only way to export a class
     */
    public function __construct(
        string $rootNamespace,
        int $modulePathSegments = 1,
        array $sharedNamespaces = [],
        array $ignoreReceivers = [],
        array $publicApiSegments = PublicApiSurface::DEFAULT_SEGMENTS,
    ) {
        $this->ignoreReceivers = array_map(static fn (string $receiver): string => trim($receiver, '\\'), $ignoreReceivers);
        $this->boundary = new ModuleBoundary(
            $rootNamespace,
            $modulePathSegments,
            $sharedNamespaces,
            $publicApiSegments,
        );
    }

    /**
     * @param string       $callingClass    the class the call is written in
     * @param list<string> $receiverClasses the classes the receiver's type resolves
     *                                      to; empty when the host could not tell
     * @param string|null  $usingClass      the class that uses the calling trait; a
     *                                      trait may call what that class holds, and
     *                                      one that no module owns acts for it
     *
     * @return list<Violation>
     */
    public function analyse(string $callingClass, array $receiverClasses, ?string $usingClass = null): array
    {
        return array_map(static fn (array $crossing): Violation => new Violation(
            sprintf('Class %s calls a method on %s from another module (%s). Cross-module access must go through a Facade.', ...$crossing),
            'gacela.crossModuleMethodCall',
            sprintf("Type-hint %s's Facade, or its interface, instead.", $crossing[2]),
        ), $this->crossings($callingClass, $receiverClasses, $usingClass));
    }

    /**
     * The same crossing without a call: `$this->invoice->total`, read or written.
     *
     * An identifier of its own, so a project can put it off and keep the calls.
     *
     * @param string       $callingClass    the class the access is written in
     * @param list<string> $receiverClasses the classes the object's type resolves to
     * @param string|null  $usingClass      the class that uses the calling trait
     *
     * @return list<Violation>
     */
    public function analysePropertyAccess(string $callingClass, array $receiverClasses, ?string $usingClass = null): array
    {
        return array_map(static fn (array $crossing): Violation => new Violation(
            sprintf('Class %s accesses a property of %s from another module (%s). Cross-module access must go through a Facade.', ...$crossing),
            'gacela.crossModulePropertyAccess',
            sprintf("Ask %s's Facade for the value, or mark the class with #[PublicApi] if the module hands it out.", $crossing[2]),
        ), $this->crossings($callingClass, $receiverClasses, $usingClass));
    }

    /**
     * @param list<string> $receiverClasses
     *
     * @return list<array{string, string, string}> the caller, the receiver and the receiver's module
     */
    private function crossings(string $callingClass, array $receiverClasses, ?string $usingClass): array
    {
        $callingModule = $this->boundary->judgedModuleOf($callingClass);
        if ($callingModule === null && $usingClass !== null) {
            $callingClass = $usingClass;
            $callingModule = $this->boundary->judgedModuleOf($usingClass);
        }

        if ($callingModule === null) {
            return [];
        }

        $usingModule = $usingClass === null ? null : $this->boundary->moduleOf($usingClass);
        $crossings = [];

        foreach ($receiverClasses as $receiver) {
            // A Facade is the sanctioned way across, and so is the interface a
            // consumer holds instead of the Facade itself.
            if ($this->isFacade($receiver)) {
                continue;
            }

            if ($this->isExempt($receiver)) {
                continue;
            }

            // Asked after the configured list, which needs no reflection.
            if ($this->boundary->isPublicApi($receiver)) {
                continue;
            }

            $module = $this->boundary->crossedBy($callingModule, $receiver);
            if ($module === null) {
                continue;
            }

            if ($usingModule !== null && $this->boundary->crossedBy($usingModule, $receiver) === null) {
                continue;
            }

            $crossings[] = [$callingClass, $receiver, $module];
        }

        return $crossings;
    }

    private function isFacade(string $class): bool
    {
        $shortName = ShortName::of($class);

        return str_ends_with($shortName, 'Facade') || str_ends_with($shortName, 'FacadeInterface');
    }

    /**
     * Two crossings are allowed.
     *
     * An exception: a module throws its own type, and a neighbour that catches it only
     * reads it.
     *
     * A named receiver, which the project declares a public contract. Naming an
     * interface or a base class covers what implements or extends it. The exact name is
     * compared first, because `is_a()` is false for a class that cannot be loaded.
     */
    private function isExempt(string $receiver): bool
    {
        if (LoadedClass::isA($receiver, Throwable::class)) {
            return true;
        }

        foreach ($this->ignoreReceivers as $ignored) {
            if (strcasecmp(ltrim($receiver, '\\'), $ignored) === 0 || LoadedClass::isA($receiver, $ignored)) {
                return true;
            }
        }

        return false;
    }
}
