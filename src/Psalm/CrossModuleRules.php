<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\Rules\CrossModuleViaFacadeAnalyser;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Stmt\ClassLike;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;

/**
 * The half of the cross-module check that matches names written in the source.
 *
 * Registered only when the consumer supplies a root namespace. The analyser lives
 * in a static, because Psalm calls handlers statically.
 *
 * @see CrossModuleCallRules for the half that resolves receivers by type
 */
final class CrossModuleRules implements AfterClassLikeAnalysisInterface
{
    private static ?CrossModuleViaFacadeAnalyser $analyser = null;

    /**
     * Null turns the rule off, so no state from an earlier config is left.
     */
    public static function configure(?CrossModuleSettings $settings): void
    {
        self::$analyser = $settings instanceof CrossModuleSettings
            ? new CrossModuleViaFacadeAnalyser(
                $settings->rootNamespace,
                $settings->modulePathSegments,
                $settings->sharedNamespaces,
                $settings->publicApiSegments,
            )
            : null;
    }

    public static function isConfigured(): bool
    {
        return self::$analyser instanceof CrossModuleViaFacadeAnalyser;
    }

    public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event): ?bool
    {
        $analyser = self::$analyser;
        if (!$analyser instanceof CrossModuleViaFacadeAnalyser) {
            return null;
        }

        $node = $event->getStmt();

        ReportedIssues::report(
            self::violationsIn($node, new StorageAnalysedClass($event->getClasslikeStorage(), $event->getCodebase())),
            $node,
            $event->getStatementsSource(),
        );

        return null;
    }

    /**
     * What the rule finds, apart from the reporting: see
     * {@see ClassRules::violationsIn()}.
     *
     * @return list<Violation>
     */
    public static function violationsIn(ClassLike $node, AnalysedClassInterface $class): array
    {
        return self::$analyser instanceof \Gacela\StaticAnalysis\Rules\CrossModuleViaFacadeAnalyser ? self::$analyser->analyse($node, $class) : [];
    }
}
