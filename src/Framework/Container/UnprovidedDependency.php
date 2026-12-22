<?php

declare(strict_types=1);

namespace Gacela\Framework\Container;

use Gacela\Framework\Exception\ErrorSuggestionHelper;

use function sprintf;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * Names an id that `getProvidedDependency()` answered with null because nothing
 * provides it, which is nearly always a typo.
 *
 * @internal
 */
final class UnprovidedDependency
{
    private const DEPRECATION = 'Gacela: %s asked for the provided dependency "%s" and nothing provides it, so it got null.'
        . ' This is deprecated and will throw in 3.0.'
        . ' If null is what you want, set it in the Provider: $container->set(\'%s\', null).%s';

    /**
     * A null that somebody registered is an answer, not a miss.
     */
    public static function report(string $factoryClass, string $id, Container $container): void
    {
        if ($container->isRegistered($id)) {
            return;
        }

        trigger_error(
            sprintf(self::DEPRECATION, $factoryClass, $id, $id, ErrorSuggestionHelper::suggestSimilar($id, $container->getRegisteredServices())),
            E_USER_DEPRECATED,
        );
    }
}
