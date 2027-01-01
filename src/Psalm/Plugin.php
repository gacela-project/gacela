<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\PluginRegistrationSocket;
use SimpleXMLElement;

/**
 * Register in `psalm.xml`:
 *
 * ```xml
 * <plugins>
 *     <pluginClass class="Gacela\Psalm\Plugin"/>
 * </plugins>
 * ```
 *
 * The cross-module check is opt-in: add a `<crossModule>` child to turn it on. See
 * {@see CrossModuleSettings}.
 */
final class Plugin implements PluginEntryPointInterface
{
    public function __invoke(PluginRegistrationSocket $registration, ?SimpleXMLElement $config = null): void
    {
        // Psalm checks class_exists($handler, false), without autoloading, so the
        // handler has to be loaded before it can be registered.
        require_once __DIR__ . '/ServiceMapPseudoMethods.php';
        require_once __DIR__ . '/ProvidedDependencyReturnType.php';
        require_once __DIR__ . '/ClassRules.php';
        require_once __DIR__ . '/CrossModuleRules.php';
        require_once __DIR__ . '/CrossModuleCallRules.php';
        require_once __DIR__ . '/DeclaredModuleDependencyRules.php';
        require_once __DIR__ . '/ServiceMapMissingRules.php';
        require_once __DIR__ . '/ServiceMapUnusedRules.php';
        require_once __DIR__ . '/TraitRules.php';

        $registration->registerHooksFromClass(ServiceMapPseudoMethods::class);
        $registration->registerHooksFromClass(ProvidedDependencyReturnType::class);
        $registration->registerHooksFromClass(ClassRules::class);

        $this->registerCrossModule($registration, CrossModuleSettings::fromPluginConfig($config));
        $this->registerModuleRules($registration, ModuleRulesSettings::fromPluginConfig($config));

        // Once for both, or a trait would be judged twice.
        if (CrossModuleRules::isConfigured() || DeclaredModuleDependencyRules::isConfigured()) {
            $registration->registerHooksFromClass(TraitRules::class);
        }

        $this->registerServiceMapMissing($registration, $config);
        $this->registerServiceMapUnused($registration, $config);
    }

    /**
     * Opt-in, because it reports a deprecation and not a mistake. Configured even when
     * absent, so no state from an earlier config is left.
     */
    private function registerServiceMapMissing(PluginRegistrationSocket $registration, ?SimpleXMLElement $config): void
    {
        $enabled = PluginXml::element($config?->serviceMapMissing) instanceof SimpleXMLElement;

        ServiceMapMissingRules::configure($enabled);

        if (!$enabled) {
            return;
        }

        $registration->registerHooksFromClass(ServiceMapMissingRules::class);
    }

    /**
     * Opt-in, because the code works. Configured even when absent, so no state from an
     * earlier config is left.
     */
    private function registerServiceMapUnused(PluginRegistrationSocket $registration, ?SimpleXMLElement $config): void
    {
        $enabled = PluginXml::element($config?->serviceMapUnused) instanceof SimpleXMLElement;

        ServiceMapUnusedRules::configure($enabled);

        if (!$enabled) {
            return;
        }

        $registration->registerHooksFromClass(ServiceMapUnusedRules::class);
    }

    /**
     * Configured even when absent, so no state from an earlier config is left.
     */
    private function registerModuleRules(PluginRegistrationSocket $registration, ?ModuleRulesSettings $settings): void
    {
        DeclaredModuleDependencyRules::configure($settings);

        if (!$settings instanceof ModuleRulesSettings) {
            return;
        }

        $registration->registerHooksFromClass(DeclaredModuleDependencyRules::class);
    }

    private function registerCrossModule(PluginRegistrationSocket $registration, ?CrossModuleSettings $settings): void
    {
        // Two halves of one check: one matches written names, the other resolves
        // receivers. Configured even when absent, so no state from an earlier config
        // is left.
        CrossModuleRules::configure($settings);
        CrossModuleCallRules::configure($settings);

        if (!$settings instanceof CrossModuleSettings) {
            return;
        }

        $registration->registerHooksFromClass(CrossModuleRules::class);
        $registration->registerHooksFromClass(CrossModuleCallRules::class);
    }
}
