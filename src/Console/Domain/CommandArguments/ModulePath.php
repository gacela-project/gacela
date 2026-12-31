<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\CommandArguments;

use Gacela\Framework\ClassResolver\ResolvableTypes;

use function explode;
use function preg_match;
use function str_replace;
use function trim;

/**
 * Whether a `make:*` path can become the classes it is about to generate. Every
 * segment ends up in a namespace and a class name, so `App/user-profile` would
 * generate files that PHP cannot load.
 */
final class ModulePath
{
    /** A PHP label. The high-byte range allows accented and non-latin names. */
    private const LABEL = '~^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$~';

    /**
     * The first segment that cannot be a namespace or class name, or null when
     * every one of them can. Segments are separated by `/` or `\`.
     */
    public static function firstUnusableSegment(string $path): ?string
    {
        foreach (explode('/', trim(str_replace('\\', '/', $path), '/')) as $segment) {
            if (preg_match(self::LABEL, $segment) !== 1) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * `App/Abstract` would become `final class AbstractFacade extends AbstractFacade`,
     * which PHP refuses, and every command that looks for modules would stop on it.
     *
     * @param list<string> $kinds the files to generate
     *
     * @return string|null the first class that would extend its own name
     */
    public static function clashWithABaseClass(string $path, bool $withShortName, array $kinds): ?string
    {
        if ($withShortName || preg_match('~(?:^|[/\\\\])abstract[/\\\\]*$~i', $path) !== 1) {
            return null;
        }

        foreach ($kinds as $kind) {
            if (isset(ResolvableTypes::BUILT_IN[$kind])) {
                return 'Abstract' . $kind;
            }
        }

        return null;
    }
}
