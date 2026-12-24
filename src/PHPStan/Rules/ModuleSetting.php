<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Rules;

use Gacela\StaticAnalysis\PublicApiSurface;
use InvalidArgumentException;

use function array_filter;
use function array_keys;
use function implode;
use function sprintf;

/**
 * The opt-in module rules, from the one setting `parameters.gacela.modules`.
 *
 * PHPStan can only leave a service out by a boolean parameter, and a second
 * switch beside the namespace would be a way to have the rules off by mistake.
 * So the services are always there, and give a rule for nothing until the
 * setting names a namespace.
 *
 * @internal used by phpstan-gacela.neon
 *
 * @phpstan-type Setting array{
 *     rootNamespace: ?string,
 *     modulePathSegments: int,
 *     sharedNamespaces: list<string>,
 *     ignoreReceivers: list<string>,
 *     publicApiSegments: ?list<string>,
 *     rulesFile: ?string,
 * }
 *
 * @psalm-type Setting = array{
 *     rootNamespace: ?string,
 *     modulePathSegments: int,
 *     sharedNamespaces: list<string>,
 *     ignoreReceivers: list<string>,
 *     publicApiSegments: ?list<string>,
 *     rulesFile: ?string,
 * }
 */
final class ModuleSetting
{
    /**
     * @param Setting $setting
     */
    public static function writtenNames(array $setting): CrossModuleViaFacadeRule|RuleForNothing
    {
        $rootNamespace = self::rootNamespaceOf($setting);

        return $rootNamespace === null ? new RuleForNothing() : new CrossModuleViaFacadeRule(
            $rootNamespace,
            $setting['modulePathSegments'],
            $setting['sharedNamespaces'],
            $setting['publicApiSegments'] ?? PublicApiSurface::DEFAULT_SEGMENTS,
        );
    }

    /**
     * @param Setting $setting
     */
    public static function methodCalls(array $setting): CrossModuleMethodCallRule|RuleForNothing
    {
        $rootNamespace = self::rootNamespaceOf($setting);

        return $rootNamespace === null ? new RuleForNothing() : new CrossModuleMethodCallRule(
            $rootNamespace,
            $setting['modulePathSegments'],
            $setting['sharedNamespaces'],
            $setting['ignoreReceivers'],
            $setting['publicApiSegments'] ?? PublicApiSurface::DEFAULT_SEGMENTS,
        );
    }

    /**
     * @param Setting $setting
     */
    public static function declaredDependencies(array $setting): DeclaredModuleDependencyRule|RuleForNothing
    {
        $rootNamespace = self::rootNamespaceOf($setting);
        $rulesFile = $setting['rulesFile'];

        return $rootNamespace === null || $rulesFile === null ? new RuleForNothing() : new DeclaredModuleDependencyRule(
            $rootNamespace,
            $rulesFile,
            $setting['modulePathSegments'],
            $setting['sharedNamespaces'],
        );
    }

    /**
     * A setting without the namespace would check nothing, and read as a green
     * check.
     *
     * @param Setting $setting
     */
    private static function rootNamespaceOf(array $setting): ?string
    {
        if ($setting['rootNamespace'] !== null) {
            return $setting['rootNamespace'];
        }

        $written = array_keys(array_filter([
            'modulePathSegments' => $setting['modulePathSegments'] !== 1,
            'sharedNamespaces' => $setting['sharedNamespaces'] !== [],
            'ignoreReceivers' => $setting['ignoreReceivers'] !== [],
            'publicApiSegments' => $setting['publicApiSegments'] !== null,
            'rulesFile' => $setting['rulesFile'] !== null,
        ]));

        if ($written !== []) {
            throw new InvalidArgumentException(sprintf(
                'parameters.gacela.modules has %s and no rootNamespace, so no rule would run. Set rootNamespace to the namespace your modules live under.',
                implode(' and ', $written),
            ));
        }

        return null;
    }
}
