<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use InvalidArgumentException;

use function array_pop;
use function array_slice;
use function count;
use function explode;
use function implode;
use function in_array;
use function strlen;
use function substr;

/**
 * Where a module begins and ends, in one place.
 *
 * Nothing in a class name says that on its own, which is why the root namespace
 * has to be supplied -- and why the rules built on this are opt-in while the
 * pillar rules are on by default.
 */
final class ModuleBoundary
{
    private readonly string $rootNamespace;

    /** @var list<string> */
    private readonly array $sharedNamespaces;

    /**
     * No defaults here on purpose: the rules built on this are the public API
     * and carry them, so a default repeated here would be a second answer to the
     * same question that nothing exercises.
     *
     * `$sharedNamespaces` and `$publicApiSegments` are two different ideas and
     * both are needed. A shared namespace is a *fully-qualified* prefix that
     * belongs to no module -- a shared kernel every module may reach into. A
     * public-api segment is the name of a *sub-namespace under a module*, which
     * that module publishes: `Shared` matches `App\Billing\Shared\Invoice` and
     * `App\Customer\Shared\Address` alike, and neither of those stops belonging
     * to the module that owns it.
     *
     * @param int          $modulePathSegments how many segments under the root identify a module
     * @param list<string> $sharedNamespaces   exempt shared kernels: references into
     *                                         them are always allowed, and classes
     *                                         inside them are not checked
     * @param list<string> $publicApiSegments  namespace segment names that mark a
     *                                         module's public sub-namespaces
     */
    public function __construct(
        string $rootNamespace,
        private readonly int $modulePathSegments,
        array $sharedNamespaces,
        private readonly array $publicApiSegments,
    ) {
        $this->rootNamespace = trim($rootNamespace, '\\');
        if ($this->rootNamespace === '') {
            throw new InvalidArgumentException('rootNamespace must name a namespace, got an empty one.');
        }

        $this->sharedNamespaces = array_map(static fn (string $namespace): string => trim($namespace, '\\'), $sharedNamespaces);
    }

    /**
     * The module a class belongs to, or null when it belongs to none -- either
     * outside the root namespace entirely, or sitting directly under it with no
     * segment left to name a module.
     */
    public function moduleOf(string $class): ?string
    {
        $class = ltrim($class, '\\');
        $prefix = $this->rootNamespace . '\\';
        if (strncasecmp($class, $prefix, strlen($prefix)) !== 0) {
            return null;
        }

        $remainder = substr($class, strlen($prefix));
        $segments = explode('\\', $remainder);
        if (count($segments) <= $this->modulePathSegments) {
            return null;
        }

        return substr($class, 0, strlen($prefix)) . implode('\\', array_slice($segments, 0, $this->modulePathSegments));
    }

    /**
     * Matching is namespace-boundary aware on purpose: on the raw prefix,
     * `App\Shared` would silently exempt `App\SharedFoo` as well.
     */
    public function isShared(string $class): bool
    {
        return NamespaceMatch::anyCovers($this->sharedNamespaces, $class);
    }

    /**
     * The module a class is checked as, or null when it is not checked: it is
     * outside every module, or in a shared namespace.
     */
    public function judgedModuleOf(string $class): ?string
    {
        return $this->isShared($class) ? null : $this->moduleOf($class);
    }

    /**
     * Whether the owning module publishes this class -- by attribute, or by
     * putting it in one of the sub-namespaces it publishes by convention.
     *
     * Whole segments are compared, never prefixes: `Event` publishes
     * `App\Billing\Event\InvoiceIssued` and leaves `App\Billing\EventHandler\Foo`
     * exactly as it was. A prefix match there would publish a module's internals
     * on the strength of a naming coincidence, which is the failure mode
     * {@see isShared()} already exists to avoid on the other list.
     *
     * A class in no module is not published by one, whatever it is annotated
     * with: there is no module for it to be the surface of.
     */
    public function isPublicApi(string $class): bool
    {
        $module = $this->moduleOf($class);
        if ($module === null) {
            return false;
        }

        if (PublicApiSurface::isDeclaredOn($class)) {
            return true;
        }

        return $this->isUnderAPublicSegment($class, $module);
    }

    /**
     * The module `$referenced` belongs to, when reaching it from `$fromModule`
     * crosses a boundary that has to be justified -- null when it does not.
     */
    public function crossedBy(string $fromModule, string $referenced): ?string
    {
        $module = $this->moduleOf($referenced);

        if ($module === null || strcasecmp($module, ltrim($fromModule, '\\')) === 0 || $this->isShared($referenced)) {
            return null;
        }

        return $module;
    }

    /**
     * The segments strictly between the module namespace and the class's own
     * short name, matched whole.
     *
     * A class sitting directly in its module -- `App\Billing\BillingFacade` --
     * has none, so nothing there is ever published by convention. Nor is
     * anything when no segment is configured, which needs no special case: there
     * is simply nothing for a segment to equal.
     *
     * The module arrives as an argument rather than being looked up again, so
     * the caller's null check is the only one and the offset below cannot be
     * measured against a different answer than the one that got us here.
     */
    private function isUnderAPublicSegment(string $class, string $module): bool
    {
        $segments = explode('\\', substr($class, strlen($module . '\\')));
        // The class's own name is not a namespace segment.
        array_pop($segments);

        foreach ($segments as $segment) {
            if (in_array($segment, $this->publicApiSegments, true)) {
                return true;
            }
        }

        return false;
    }
}
