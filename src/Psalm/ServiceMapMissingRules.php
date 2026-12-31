<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\Rules\ServiceMapMissingAnalyser;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Stmt\ClassLike;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;

/**
 * Pillar accessors still resolved from a `@method` docblock, checked per class.
 *
 * Opt-in, because it reports a deprecation: on 2.x the code still works. The on/off
 * state lives in a static, because Psalm calls handlers statically.
 *
 * @see ServiceMapMissingAnalyser for what is checked and why
 */
final class ServiceMapMissingRules implements AfterClassLikeAnalysisInterface
{
    private static ?ServiceMapMissingAnalyser $analyser = null;

    /**
     * False turns the rule off, so no state from an earlier config is left.
     */
    public static function configure(bool $enabled): void
    {
        self::$analyser = $enabled ? new ServiceMapMissingAnalyser() : null;
    }

    public static function isConfigured(): bool
    {
        return self::$analyser instanceof ServiceMapMissingAnalyser;
    }

    public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event): ?bool
    {
        if (!self::$analyser instanceof ServiceMapMissingAnalyser) {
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
        return self::$analyser instanceof ServiceMapMissingAnalyser
            ? self::$analyser->analyse($node, $class)
            : [];
    }
}
