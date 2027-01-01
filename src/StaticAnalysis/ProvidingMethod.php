<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis;

use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\ProvidesScanner;
use ReflectionClass;
use Throwable;

use function strcasecmp;
use function strrpos;
use function substr;

/**
 * The `#[Provides]` method behind `getProvidedDependency(Provider::SOME_ID)`.
 */
final class ProvidingMethod
{
    /**
     * Only for the Provider in the caller's own namespace, because that is the one the
     * Factory runs. Another module's Provider may register the same id as another type.
     *
     * @param string $provider the class whose constant the call names
     */
    public static function nameFor(string $caller, string $provider, string $id): ?string
    {
        if (strcasecmp(self::namespaceOf($caller), self::namespaceOf($provider)) !== 0
            || !LoadedClass::exists($provider)
            || !LoadedClass::isA($provider, AbstractProvider::class)
        ) {
            return null;
        }

        $method = null;

        try {
            foreach (ProvidesScanner::entriesFor(new ReflectionClass($provider)) as $entry) {
                // The last one wins, as in the container.
                if ($entry['id'] === $id) {
                    $method = $entry['method']->getName();
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $method;
    }

    private static function namespaceOf(string $class): string
    {
        $end = strrpos($class, '\\');

        return $end === false ? '' : substr($class, 0, $end);
    }
}
