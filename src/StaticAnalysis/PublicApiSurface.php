<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use Gacela\Framework\Attribute\PublicApi;
use ReflectionClass;

/**
 * What a module publishes. Read with plain reflection and not through each host's
 * own API, so PHPStan and Psalm agree.
 */
final class PublicApiSurface
{
    /**
     * The sub-namespaces a module publishes by convention, unless a project says
     * otherwise. Named once so PHPStan and Psalm cannot drift apart on it.
     *
     * @var list<string>
     */
    public const DEFAULT_SEGMENTS = ['Shared', 'Transfer', 'Dto', 'Event'];

    /**
     * Whether the class itself carries `#[PublicApi]`. Parents and interfaces do not
     * count, or publishing a base class would publish everything that extends it.
     *
     * False for a trait, which no other module can name, and for anything that cannot
     * be loaded. `class_exists()` may run arbitrary project code through the
     * autoloader, so the `catch` covers any `Throwable`.
     */
    public static function isDeclaredOn(string $class): bool
    {
        return LoadedClass::exists($class)
            && (new ReflectionClass($class))->getAttributes(PublicApi::class) !== [];
    }
}
