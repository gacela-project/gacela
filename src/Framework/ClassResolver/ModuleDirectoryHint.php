<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver;

use ReflectionClass;
use Throwable;

use function array_slice;
use function basename;
use function dirname;
use function file_get_contents;
use function glob;
use function in_array;
use function is_array;
use function is_string;
use function ltrim;
use function sprintf;
use function strrpos;
use function substr;

/**
 * Looks in the caller's own directory for the class the resolver could not find,
 * because usually the file is there but:
 *
 *  - it declares something else, typically a namespace that does not match where
 *    the file lives;
 *  - or it extends the right base class under a name nothing looks for.
 *
 * The file's contents are read instead of comparing names for similarity, so
 * `WalletFacade.php` is never suggested for `WalletProvider`.
 */
final class ModuleDirectoryHint
{
    private const MAX_HINTS = 3;

    /** The token kinds a parent class name can arrive as after `extends`. */
    private const NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    /**
     * @param object|class-string $caller
     * @param list<string> $triedClassNames the candidates the finder built, in the order it tried them
     *
     * @return list<string>
     */
    public static function findNear(object|string $caller, string $resolvableType, array $triedClassNames): array
    {
        $expected = [];
        foreach ($triedClassNames as $className) {
            $expected[self::shortNameOf($className)] = ltrim($className, '\\');
        }

        $hints = [];

        foreach (self::phpFilesBeside($caller) as $file) {
            $hint = self::describe($file, $resolvableType, $expected);
            if ($hint !== null) {
                $hints[] = $hint;
            }
        }

        return array_slice($hints, 0, self::MAX_HINTS);
    }

    /**
     * The PHP files in the caller's own directory. A caller without a file must
     * give an empty list: an empty path would list the filesystem root.
     *
     * @param object|class-string $caller
     *
     * @return list<string>
     */
    private static function phpFilesBeside(object|string $caller): array
    {
        $fileName = self::fileOf($caller);

        return $fileName === null
            ? []
            : (glob(dirname($fileName) . '/*.php') ?: []);
    }

    /**
     * @param array<string,string> $expected short class name => the candidate it came from
     */
    private static function describe(string $file, string $resolvableType, array $expected): ?string
    {
        $shortName = basename($file, '.php');

        if (isset($expected[$shortName])) {
            return sprintf(
                '%s does not declare `%s` -- check the namespace it declares',
                basename($file),
                $expected[$shortName],
            );
        }

        if (self::extendsTheBaseClassOf($file, $resolvableType)) {
            // The name is left out when there is none: the candidates cannot be
            // rebuilt without a bootstrapped Config.
            $wanted = self::firstOf($expected);

            return sprintf(
                '%s extends Abstract%s under another name%s',
                basename($file),
                $resolvableType,
                $wanted === '' ? '' : sprintf(' -- the resolver looks for `%s`', $wanted),
            );
        }

        return null;
    }

    /**
     * @param array<string,string> $expected
     */
    private static function firstOf(array $expected): string
    {
        foreach ($expected as $className) {
            return $className;
        }

        return '';
    }

    /**
     * A kind registered through `addResolvableType()` gets the same check against
     * its own `Abstract*` base, and matches nothing when there is none.
     */
    private static function extendsTheBaseClassOf(string $file, string $resolvableType): bool
    {
        $content = file_get_contents($file);
        if ($content === false) {
            return false;
        }

        return self::extendsClassNamed($content, 'Abstract' . $resolvableType);
    }

    /**
     * Read from the tokens, because the text "extends AbstractProvider" also
     * appears in docblocks. A fully-qualified name is a single token too.
     */
    private static function extendsClassNamed(string $content, string $baseClass): bool
    {
        $awaitingParent = false;

        foreach (token_get_all($content) as $token) {
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_EXTENDS) {
                $awaitingParent = true;
                continue;
            }

            if (!$awaitingParent) {
                continue;
            }

            if (in_array($token[0], self::NAME_TOKENS, true)) {
                if (self::shortNameOf($token[1]) === $baseClass) {
                    return true;
                }

                // Not this one; keep reading, a file may declare more than one class.
                $awaitingParent = false;
            }
        }

        return false;
    }

    /**
     * @param object|class-string $caller
     */
    private static function fileOf(object|string $caller): ?string
    {
        try {
            $fileName = (new ReflectionClass($caller))->getFileName();
        } catch (Throwable) {
            return null;
        }

        return is_string($fileName) ? $fileName : null;
    }

    private static function shortNameOf(string $className): string
    {
        $lastSeparator = strrpos($className, '\\');

        return $lastSeparator === false
            ? $className
            : substr($className, $lastSeparator + 1);
    }
}
