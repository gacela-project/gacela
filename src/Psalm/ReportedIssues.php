<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\Psalm\Issue\GacelaCacheableKeyIgnoresArguments;
use Gacela\Psalm\Issue\GacelaCacheableWithoutCachedCall;
use Gacela\Psalm\Issue\GacelaCrossModuleAccess;
use Gacela\Psalm\Issue\GacelaCrossModuleMethodCall;
use Gacela\Psalm\Issue\GacelaCrossModulePropertyAccess;
use Gacela\Psalm\Issue\GacelaDeclaredModuleDependency;
use Gacela\Psalm\Issue\GacelaFacadeInstantiation;
use Gacela\Psalm\Issue\GacelaFacadeInterfaceDrift;
use Gacela\Psalm\Issue\GacelaFacadeOnlyDelegates;
use Gacela\Psalm\Issue\GacelaFactoryFacadeAccess;
use Gacela\Psalm\Issue\GacelaServiceMapMissing;
use Gacela\Psalm\Issue\GacelaServiceMapUnused;
use Gacela\Psalm\Issue\GacelaSuffixExtends;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node;
use Psalm\CodeLocation;
use Psalm\Issue\PluginIssue;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;

use function array_keys;

/**
 * Turns the findings into Psalm's own issue objects: PHPStan suppresses on an error
 * identifier, Psalm on an issue class name.
 *
 * The map must cover every identifier, or that rule cannot be suppressed;
 * `ReportedIssuesTest` checks it. An unknown identifier is skipped, so our mistake
 * does not crash a consumer's run.
 *
 * @internal
 */
final class ReportedIssues
{
    /** @var array<string, class-string<PluginIssue>> */
    private const BY_IDENTIFIER = [
        'gacela.suffixExtends' => GacelaSuffixExtends::class,
        'gacela.facadeOnlyDelegates' => GacelaFacadeOnlyDelegates::class,
        'gacela.cacheableKeyIgnoresArguments' => GacelaCacheableKeyIgnoresArguments::class,
        'gacela.cacheableWithoutCachedCall' => GacelaCacheableWithoutCachedCall::class,
        'gacela.factoryInstantiatesFacade' => GacelaFacadeInstantiation::class,
        'gacela.factoryCallsGetFacade' => GacelaFactoryFacadeAccess::class,
        'gacela.facadeInterfaceDrift' => GacelaFacadeInterfaceDrift::class,
        'gacela.crossModuleWithoutFacade' => GacelaCrossModuleAccess::class,
        'gacela.crossModuleMethodCall' => GacelaCrossModuleMethodCall::class,
        'gacela.crossModulePropertyAccess' => GacelaCrossModulePropertyAccess::class,
        'gacela.declaredModuleDependency' => GacelaDeclaredModuleDependency::class,
        'gacela.serviceMapMissing' => GacelaServiceMapMissing::class,
        'gacela.serviceMapUnused' => GacelaServiceMapUnused::class,
    ];

    /**
     * @param list<Violation> $violations
     * @param Node            $analysedNode the node to locate a finding at when
     *                                      it carries none of its own
     * @param array<int, string> $suppressed issues suppressed on the class-like,
     *                                      for a hook whose source is the file;
     *                                      by the offset in the file, which is how
     *                                      Psalm marks a suppression as used
     */
    public static function report(array $violations, Node $analysedNode, StatementsSource $source, array $suppressed = []): void
    {
        foreach ($violations as $violation) {
            $issue = self::toIssue($violation, $analysedNode, $source);

            if ($issue instanceof PluginIssue) {
                IssueBuffer::maybeAdd($issue, $source->getSuppressedIssues() + $suppressed);
            }
        }
    }

    /**
     * One finding as the issue Psalm will report, or null when no rule owns the
     * identifier. Kept apart from {@see report()}, because `IssueBuffer` needs a live
     * `ProjectAnalyzer` that a unit test cannot supply.
     *
     * @param Node $analysedNode the node to locate a finding at when it carries
     *                           none of its own
     */
    public static function toIssue(Violation $violation, Node $analysedNode, StatementsSource $source): ?PluginIssue
    {
        $issue = self::issueFor($violation->identifier);
        if ($issue === null) {
            return null;
        }

        return new $issue(
            // Psalm has no separate field for a tip.
            $violation->messageWithTip(),
            new CodeLocation($source, $violation->node ?? $analysedNode),
        );
    }

    /**
     * The identifiers this can report, for the test that holds the map complete
     * against the rules.
     *
     * @return list<string>
     */
    public static function mappedIdentifiers(): array
    {
        return array_keys(self::BY_IDENTIFIER);
    }

    /**
     * @return class-string<PluginIssue>|null
     */
    public static function issueFor(string $identifier): ?string
    {
        return self::BY_IDENTIFIER[$identifier] ?? null;
    }
}
