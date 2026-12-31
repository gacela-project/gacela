<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\PublicApiSurface;
use Psalm\Exception\ConfigException;
use SimpleXMLElement;

/**
 * The cross-module check's configuration, read off the `<pluginClass>` element. It
 * needs the consumer's root namespace, so it is off by default:
 *
 * ```xml
 * <pluginClass class="Gacela\Psalm\Plugin">
 *     <crossModule rootNamespace="App\Modules" modulePathSegments="1">
 *         <sharedNamespace>App\Modules\Shared</sharedNamespace>
 *         <ignoreReceiver>App\Modules\Shop\GlobalEnvironmentInterface</ignoreReceiver>
 *         <publicApiSegment>Shared</publicApiSegment>
 *         <publicApiSegment>Transfer</publicApiSegment>
 *     </crossModule>
 * </pluginClass>
 * ```
 *
 * `<publicApiSegment>` names a sub-namespace under a module that the module
 * publishes: `App\Modules\Shop\Transfer\Order` may be used from anywhere. The
 * default is {@see PublicApiSurface::DEFAULT_SEGMENTS}; a single empty
 * `<publicApiSegment/>` leaves `#[PublicApi]` as the only way to export.
 *
 * `<sharedNamespace>` is a fully-qualified prefix that belongs to no module.
 */
final class CrossModuleSettings
{
    /**
     * @param list<string> $sharedNamespaces
     * @param list<string> $ignoreReceivers   read by the method-call half only: it is
     *                                        about what a call may land on, and the other
     *                                        half matches written names rather than receivers
     * @param list<string> $publicApiSegments read by both halves: what a module
     *                                        exports is the same question whether
     *                                        its name is written or its type resolved
     */
    private function __construct(
        public readonly string $rootNamespace,
        public readonly int $modulePathSegments,
        public readonly array $sharedNamespaces,
        public readonly array $ignoreReceivers = [],
        public readonly array $publicApiSegments = PublicApiSurface::DEFAULT_SEGMENTS,
    ) {
    }

    /**
     * Null when no `<crossModule>` is present, which leaves the rule off. One without a
     * `rootNamespace` throws, or the boundary would never be checked and nothing would
     * say so.
     *
     * @throws ConfigException
     */
    public static function fromPluginConfig(?SimpleXMLElement $config): ?self
    {
        $crossModule = PluginXml::element($config?->crossModule);
        if (!$crossModule instanceof SimpleXMLElement) {
            return null;
        }

        PluginXml::rejectUnknown($crossModule, ['rootNamespace', 'modulePathSegments'], ['sharedNamespace', 'ignoreReceiver', 'publicApiSegment']);

        return new self(
            PluginXml::requiredAttribute(
                $crossModule,
                'rootNamespace',
                'without it there is no way to tell where a module begins.',
            ),
            PluginXml::modulePathSegments($crossModule),
            PluginXml::sharedNamespaces($crossModule),
            PluginXml::ignoreReceivers($crossModule),
            PluginXml::publicApiSegments($crossModule),
        );
    }
}
