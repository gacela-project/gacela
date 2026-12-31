<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor;

use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Container\Container;
use Throwable;

use function is_subclass_of;
use function sprintf;

/**
 * What one Provider stores, read off a throwaway scope.
 *
 * @internal
 */
final class ProviderServices
{
    /**
     * A Provider that cannot run outside its deployment is reported instead of
     * crashing the diagnosis of every other one. A class that is not a Provider
     * is skipped rather than instantiated and run.
     *
     * @param list<string> $warnings
     *
     * @return list<string>
     */
    public static function registeredBy(string $providerClass, array &$warnings): array
    {
        if (!is_subclass_of($providerClass, AbstractProvider::class)) {
            return [];
        }

        try {
            $provider = new $providerClass();

            $container = new Container();
            $provider->register($container);

            return $container->getRegisteredServices();
        } catch (Throwable $throwable) {
            $warnings[] = sprintf('%s failed to run: %s', $providerClass, $throwable->getMessage());

            return [];
        }
    }
}
