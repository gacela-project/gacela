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
 * Where a module begins and ends. A class name does not say that, so the root
 * namespace has to be supplied, and the rules built on this are opt-in.
 */
final class ModuleBoundary
{
    private readonly string $rootNamespace;

    /** @var list<string> */
    private readonly array $sharedNamespaces;

    /**
     * No defaults here: the rules built on this are the public API and carry them.
     *
     * A shared namespace is a fully-qualified prefix that belongs to no module. A
     * public-api segment is the name of a sub-namespace that a module publishes:
     * `Shared` matches `App\Billing\Shared\Invoice` and `App\Customer\Shared\Address`,
     * which still belong to their modules.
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
     * The module a class belongs to, or null when it is outside the root namespace or
     * directly under it.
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
     * Matched on the namespace boundary: `App\Shared` does not exempt `App\SharedFoo`.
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
     * Whether the owning module publishes this class, by attribute or by putting it in
     * a sub-namespace it publishes by convention. False for a class in no module.
     *
     * Whole segments are compared: `Event` publishes
     * `App\Billing\Event\InvoiceIssued` and not `App\Billing\EventHandler\Foo`.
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
     * The module `$referenced` belongs to, when reaching it from `$fromModule` crosses
     * a boundary, and null when it does not.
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
     * Compares the segments between the module namespace and the class's own short
     * name. A class directly in its module, such as `App\Billing\BillingFacade`, has
     * none.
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
