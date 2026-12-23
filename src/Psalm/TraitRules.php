<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use PhpParser\Comment\Doc;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

use function preg_match_all;

use const PREG_OFFSET_CAPTURE;

/**
 * The rules about what a source names, applied to traits.
 *
 * Psalm fires no class hook for a trait, and the hook of a class that uses one
 * does not include its body, so code moved into a trait was never judged. A
 * file is analysed once, however many classes use the trait.
 */
final class TraitRules implements AfterFileAnalysisInterface
{
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        foreach (self::traitsIn($event->getStmts()) as $name => $trait) {
            $class = new AnalysedTrait($name);

            ReportedIssues::report(
                [...CrossModuleRules::violationsIn($trait, $class), ...DeclaredModuleDependencyRules::violationsIn($trait, $class)],
                $trait,
                $event->getStatementsSource(),
                self::suppressedOn($trait),
            );
        }
    }

    /**
     * Read here because the source of a file hook knows only what is suppressed
     * for the whole file.
     *
     * @return array<int, string> by the offset of the name in the file
     */
    public static function suppressedOn(Trait_ $trait): array
    {
        $docComment = $trait->getDocComment();
        if (!$docComment instanceof Doc) {
            return [];
        }

        preg_match_all('/@psalm-suppress\s+(\w+(?:\s*,\s*\w+)*)/', $docComment->getText(), $lists, PREG_OFFSET_CAPTURE);

        $issues = [];
        foreach ($lists[1] as [$list, $start]) {
            preg_match_all('/\w+/', $list, $names, PREG_OFFSET_CAPTURE);
            foreach ($names[0] as [$name, $offset]) {
                $issues[$docComment->getStartFilePos() + $start + $offset] = $name;
            }
        }

        return $issues;
    }

    /**
     * @param array<array-key, Stmt> $statements
     *
     * @return array<string, Trait_> fully qualified name => node
     */
    public static function traitsIn(array $statements, string $namespace = ''): array
    {
        $traits = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Namespace_) {
                $traits += self::traitsIn($statement->stmts, (string) $statement->name?->toString());
            } elseif ($statement instanceof Trait_ && $statement->name instanceof Identifier) {
                $traits[($namespace === '' ? '' : $namespace . '\\') . $statement->name->toString()] = $statement;
            }
        }

        return $traits;
    }
}
