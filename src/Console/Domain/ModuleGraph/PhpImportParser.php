<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ModuleGraph;

use function array_column;
use function count;
use function explode;
use function in_array;
use function is_array;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function strpos;
use function substr;
use function token_get_all;
use function trim;

use const PREG_OFFSET_CAPTURE;

/**
 * Extracts the class imports a php file declares.
 *
 * The tokenizer is used for one thing only: finding the `use` statements that
 * sit at the top level. A `use` inside a class body imports a trait, which is a
 * different relationship, and collecting it would change the graph rather than
 * correct it. Everything after that is text handling, because the body of a use
 * statement is a comma-separated list with an optional `prefix{...}` group and
 * optional `as` aliases -- and nothing else.
 *
 * @psalm-type ImportedName = array{name: string, line: int}
 */
final class PhpImportParser
{
    /**
     * @return list<string> fully qualified class names, in declaration order
     */
    public function importsIn(string $phpSource): array
    {
        return array_column($this->importsWithLinesIn($phpSource), 'name');
    }

    /**
     * The same imports, each with the line its `use` statement opens on.
     *
     * Split from {@see importsIn()} for whoever has to point a reader at the
     * import rather than merely count it: a boundary violation is a fact about
     * one line of one file, and "somewhere in this module" is the difference
     * between a finding somebody fixes and one they go looking for.
     *
     * Every name in a statement carries that statement's line, so the entries of
     * a group spanning five lines all report the `use`. That is the line worth
     * showing anyway, and pinning each entry to its own would mean tokenizing
     * the group body a second time for a distinction no reader needs.
     *
     * @return list<ImportedName> in declaration order
     */
    public function importsWithLinesIn(string $phpSource): array
    {
        $imports = [];

        foreach ($this->topLevelUseStatements($phpSource) as $statement) {
            foreach ($this->namesIn($statement['text']) as $name) {
                // `use \App\Billing\Invoice;` is legal and means the same import;
                // the leading separator is not part of the name modules match on.
                $imports[] = ['name' => ltrim($name, '\\'), 'line' => $statement['line']];
            }
        }

        return $imports;
    }

    /**
     * The text between each top-level `use` and its `;`, and the line the `use`
     * itself sits on.
     *
     * A grouped import's own braces are part of that text, so they are consumed
     * here rather than counted as a class body.
     *
     * @return list<array{text: string, line: int}>
     */
    private function topLevelUseStatements(string $phpSource): array
    {
        $tokens = $this->tokensUpToTheLastImport($phpSource);
        $statements = [];
        $depth = 0;

        for ($index = 0, $total = count($tokens); $index < $total; ++$index) {
            $token = $tokens[$index];

            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;
            } elseif ($token === '}') {
                --$depth;
            } elseif (is_array($token) && $token[0] === T_NAMESPACE) {
                // The imports of `namespace App { ... }` are top level, so its
                // brace opens no level. The one that closes it is below zero,
                // where nothing but the next namespace can follow.
                $index = $this->endOfNamespaceDeclaration($tokens, $index);
                $depth = 0;
            } elseif ($depth === 0 && is_array($token) && $token[0] === T_USE && $this->opensAnImport($tokens, $index)) {
                $line = $token[2];
                $statement = '';
                for (++$index; $index < $total && $tokens[$index] !== ';'; ++$index) {
                    $current = $tokens[$index];
                    $statement .= match (true) {
                        !is_array($current) => $current,
                        in_array($current[0], [T_COMMENT, T_DOC_COMMENT], true) => ' ',
                        default => $current[1],
                    };
                }

                $statements[] = ['text' => $statement, 'line' => $line];
            }
        }

        return $statements;
    }

    /**
     * Tokenizing is nearly the whole cost here, and the class bodies after the
     * imports are most of a file, so the source is cut after the last import.
     * The match is loose: the word in a comment or a string only moves the cut
     * further down, never in front of an import.
     *
     * @return list<array{0: int, 1: string, 2: int}|string>
     */
    private function tokensUpToTheLastImport(string $phpSource): array
    {
        $count = preg_match_all('/\buse\b(?!\s*\()/i', $phpSource, $uses, PREG_OFFSET_CAPTURE);
        if ($count === 0) {
            return [];
        }

        $end = $count === false ? false : strpos($phpSource, ';', $uses[0][$count - 1][1]);
        if ($end !== false) {
            $tokens = token_get_all(substr($phpSource, 0, $end + 1));

            // Any other last token was split by the cut: that `;` belongs to a
            // comment or a string, and the statement may go on after it.
            if (end($tokens) === ';') {
                return $tokens;
            }
        }

        return token_get_all($phpSource);
    }

    /**
     * The index of the `;` or the `{` that ends `namespace App\Billing`.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function endOfNamespaceDeclaration(array $tokens, int $index): int
    {
        while (isset($tokens[$index]) && $tokens[$index] !== ';' && $tokens[$index] !== '{') {
            ++$index;
        }

        return $index;
    }

    /**
     * `function () use ($rate)` binds variables, and `#[Route(use: 'x')]` names
     * an argument. Neither imports anything.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function opensAnImport(array $tokens, int $useIndex): bool
    {
        for ($index = $useIndex + 1; isset($tokens[$index]); ++$index) {
            $token = $tokens[$index];
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $token !== '(' && $token !== ':';
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $statement): array
    {
        $statement = trim($statement);

        // `use function` / `use const` name a function or a constant, not a
        // class, and outside a group the modifier applies to every entry.
        if ($this->isNonClassImport($statement)) {
            return [];
        }

        if (preg_match('/^(.*?)\{(.*)}$/s', $statement, $matches) === 1) {
            // The prefix runs from the already-trimmed start to the brace, so
            // it carries no whitespace of its own.
            return $this->groupedNames($matches[1], $matches[2]);
        }

        $names = [];
        foreach (explode(',', $statement) as $entry) {
            $name = $this->nameOf($entry);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Inside a group php allows the modifier per entry, so a mixed group still
     * contributes its class entries.
     *
     * @return list<string>
     */
    private function groupedNames(string $prefix, string $body): array
    {
        $names = [];

        foreach (explode(',', $body) as $entry) {
            if ($this->isNonClassImport(trim($entry))) {
                continue;
            }

            $name = $this->nameOf($entry);
            if ($name !== '') {
                $names[] = $prefix . $name;
            }
        }

        return $names;
    }

    /**
     * The keywords are case-insensitive and any whitespace may follow them, so
     * `use FUNCTION App\helper;` is the same statement as the lowercase form.
     * Requiring the whitespace keeps a class named `Functional` a class.
     */
    private function isNonClassImport(string $entry): bool
    {
        return preg_match('/^(?:function|const)\s/i', $entry) === 1;
    }

    /**
     * The imported name, with any `as` alias dropped -- the alias renames the
     * import locally and says nothing about which module it came from.
     */
    private function nameOf(string $entry): string
    {
        // Split on the alias keyword, which consumes the whitespace around it,
        // so only the entry's own outer padding has to go.
        $parts = preg_split('/\s+as\s+/i', trim($entry));

        return $parts === false ? '' : $parts[0];
    }
}
