<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\CommandArguments;

use RuntimeException;

use function sprintf;
use function str_contains;
use function str_replace;
use function strcasecmp;
use function strlen;
use function strncasecmp;
use function strpos;
use function substr;

final class CommandArgumentsException extends RuntimeException
{
    public static function noPsr4Mapping(string $desiredNamespace): self
    {
        $separator = strpos($desiredNamespace, '/');

        return new self(sprintf(
            "composer.json maps no namespace to a directory, so there is nowhere to write %s. Add this to it, then run `composer dump-autoload`:\n\n"
            . '  "autoload": { "psr-4": { "%s\\\\": "src/" } }',
            $desiredNamespace,
            $separator === false ? 'App' : substr($desiredNamespace, 0, $separator),
        ));
    }

    /**
     * @param list<string> $knownPsr4
     */
    public static function noAutoloadPsr4MatchFound(string $desiredNamespace, array $knownPsr4 = []): self
    {
        $parsedKnownPsr4 = array_map(
            static fn (string $prefix): string => rtrim($prefix, '\\'),
            $knownPsr4,
        );

        return new self(
            sprintf(
                'No autoload psr-4 match found for %s. Known PSR-4: %s%s',
                $desiredNamespace,
                implode(', ', $parsedKnownPsr4),
                self::suggestionFor($desiredNamespace, $parsedKnownPsr4),
            ),
        );
    }

    /**
     * The two slips that name one obvious path: a prefix in the wrong case
     * (`app/Blog`), and a module with no prefix at all (`Blog`).
     *
     * @param list<string> $knownPrefixes
     */
    private static function suggestionFor(string $desiredNamespace, array $knownPrefixes): string
    {
        foreach ($knownPrefixes as $prefix) {
            $path = str_replace('\\', '/', $prefix) . '/';
            if (strcasecmp($desiredNamespace . '/', $path) === 0) {
                return '';
            }

            if (strncasecmp($desiredNamespace, $path, strlen($path)) === 0) {
                return sprintf('. Did you mean %s%s?', $path, substr($desiredNamespace, strlen($path)));
            }
        }

        if ($desiredNamespace === '' || $knownPrefixes === [] || str_contains($desiredNamespace, '/')) {
            return '';
        }

        return sprintf('. Did you mean %s/%s?', str_replace('\\', '/', $knownPrefixes[0]), $desiredNamespace);
    }
}
