<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\Rules\ServiceMapUnusedAnalyser;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Stmt\ClassLike;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;

/**
 * `#[ServiceMap]` accessors that the class never calls, checked per class.
 *
 * Opt-in, because the code works with them. The on/off state lives in a static, because
 * Psalm calls handlers statically.
 *
 * @see ServiceMapUnusedAnalyser for what is checked and why
 */
final class ServiceMapUnusedRules implements AfterClassLikeAnalysisInterface
{
    private static ?ServiceMapUnusedAnalyser $analyser = null;

    /**
     * False turns the rule off, so no state from an earlier config is left.
     */
    public static function configure(bool $enabled): void
    {
        self::$analyser = $enabled ? new ServiceMapUnusedAnalyser() : null;
    }

    public static function isConfigured(): bool
    {
        return self::$analyser instanceof ServiceMapUnusedAnalyser;
    }

    public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event): ?bool
    {
        if (!self::$analyser instanceof ServiceMapUnusedAnalyser) {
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
        return self::$analyser instanceof ServiceMapUnusedAnalyser
            ? self::$analyser->analyse($node, $class)
            : [];
    }
}
