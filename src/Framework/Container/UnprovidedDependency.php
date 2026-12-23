<?php

declare(strict_types=1);

namespace Gacela\Framework\Container;

use Gacela\Framework\Exception\ErrorSuggestionHelper;

use function class_exists;
use function interface_exists;
use function sprintf;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * Names an id that `getProvidedDependency()` answered with null because nothing
 * provides it: a typo, an interface without a binding, or a binding to a name
 * that is not a class.
 *
 * @internal
 */
final class UnprovidedDependency
{
    private const DEPRECATION = 'Gacela: %s asked for the provided dependency "%s" and %s, so it got null.'
        . ' This is deprecated and will throw in 3.0.%s';

    private const SET_NULL = ' If null is what you want, set it in the Provider: $container->set(%s, null).';

    /**
     * A null that somebody registered is an answer, not a miss.
     */
    public static function report(string $factoryClass, string $id, Container $container, string $rootDir = ''): void
    {
        if ($container->isStored($id)) {
            return;
        }

        $missingClass = $container->missingClassBehind($id);
        if ($missingClass === null && $container->has($id)) {
            return;
        }

        [$reason, $advice] = match (true) {
            $missingClass !== null => [
                sprintf('it is bound to "%s", which is not a class', $missingClass),
                ' Check the name in addBinding(), and the `use` line for it in gacela.php. For another id, use addAlias().',
            ],
            // It exists, so it is no typo and resembles nothing by accident.
            interface_exists($id) || class_exists($id) => [
                'nothing provides it',
                sprintf(' Bind it to a class in gacela.php: $config->addBinding(\%s::class, YourImplementation::class).', $id)
                . sprintf(self::SET_NULL, '\\' . $id . '::class'),
            ],
            default => [
                'nothing provides it',
                sprintf(self::SET_NULL, "'" . $id . "'") . ErrorSuggestionHelper::suggestSimilar($id, $container->getRegisteredServices()),
            ],
        };

        trigger_error(
            sprintf(self::DEPRECATION, $factoryClass, $id, $reason, $advice . ErrorSuggestionHelper::configFileElsewhere($rootDir)),
            E_USER_DEPRECATED,
        );
    }
}
