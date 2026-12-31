<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFacade;
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\AbstractProvider;
use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\ClassAnalyserInterface;
use Gacela\StaticAnalysis\MethodAnalyserInterface;
use Gacela\StaticAnalysis\Rules\CacheableKeyIgnoresArgumentsAnalyser;
use Gacela\StaticAnalysis\Rules\CacheableWithoutCachedCallAnalyser;
use Gacela\StaticAnalysis\Rules\FacadeInterfaceInSyncAnalyser;
use Gacela\StaticAnalysis\Rules\FacadeOnlyDelegatesAnalyser;
use Gacela\StaticAnalysis\Rules\FactoryDoesNotCallFacadeAnalyser;
use Gacela\StaticAnalysis\Rules\SuffixExtendsAnalyser;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Stmt\ClassLike;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;

/**
 * Runs the Gacela architecture rules of `Gacela\StaticAnalysis` under Psalm, the
 * same ones `phpstan-gacela.neon` registers.
 *
 * The facade-method rule runs from here too: an `AfterFunctionLikeAnalysis` handler
 * does not get the class storage it needs, except through `@internal` Psalm code.
 *
 * `CrossModuleViaFacadeAnalyser` is not here, because it needs the consumer's root
 * namespace and is registered from plugin config.
 */
final class ClassRules implements AfterClassLikeAnalysisInterface
{
    /** @var list<ClassAnalyserInterface>|null */
    private static ?array $classAnalysers = null;

    /** @var list<MethodAnalyserInterface>|null */
    private static ?array $methodAnalysers = null;

    public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event): ?bool
    {
        $node = $event->getStmt();
        AttributeNames::resolveIn($node, $event->getStatementsSource()->getAliases());

        ReportedIssues::report(
            self::violationsIn($node, new StorageAnalysedClass($event->getClasslikeStorage(), $event->getCodebase())),
            $node,
            $event->getStatementsSource(),
        );

        return null;
    }

    /**
     * Everything the class-level rules find, each pinned to the node it belongs to.
     * Kept apart from the reporting, because Psalm's IssueBuffer needs a live
     * ProjectAnalyzer that a unit test cannot supply.
     *
     * @return list<Violation>
     */
    public static function violationsIn(ClassLike $node, AnalysedClassInterface $class): array
    {
        $violations = [];

        foreach (self::classAnalysers() as $analyser) {
            foreach ($analyser->analyse($node, $class) as $violation) {
                $violations[] = $violation;
            }
        }

        foreach ($node->getMethods() as $method) {
            foreach (self::methodAnalysers() as $analyser) {
                foreach ($analyser->analyse($method, $class) as $violation) {
                    $violations[] = $violation->at($method);
                }
            }
        }

        return $violations;
    }

    /**
     * The method-level rules, listed the way the class-level ones are.
     *
     * @return list<MethodAnalyserInterface>
     */
    private static function methodAnalysers(): array
    {
        return self::$methodAnalysers ??= [
            new FacadeOnlyDelegatesAnalyser(),
            new CacheableKeyIgnoresArgumentsAnalyser(),
        ];
    }

    /**
     * Built once. The rules hold only their configuration, and this runs for
     * every class-like in a project.
     *
     * @return list<ClassAnalyserInterface>
     */
    private static function classAnalysers(): array
    {
        return self::$classAnalysers ??= [
            new CacheableWithoutCachedCallAnalyser(),
            new SuffixExtendsAnalyser('Facade', AbstractFacade::class),
            new SuffixExtendsAnalyser('Factory', AbstractFactory::class),
            new SuffixExtendsAnalyser('Provider', AbstractProvider::class),
            new SuffixExtendsAnalyser('Config', AbstractConfig::class),
            new FactoryDoesNotCallFacadeAnalyser(),
            new FacadeInterfaceInSyncAnalyser(),
        ];
    }
}
