<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use function array_flip;
use function basename;
use function strlen;
use function strpos;
use function strrpos;
use function substr;

/**
 * A config file that refines another file the same base pattern matched.
 *
 * `config/*.php` also matches the environment files, such as `app-prod.php`. If
 * the base layer read them, every environment would get the production values.
 *
 * The rule: strip one or more trailing `-<segment>` parts, before the first dot,
 * from a basename. If another matched file has that name, this one is its layer.
 * It mirrors {@see PathNormalizer\WithSuffixAbsolutePathStrategy}. The declared
 * environments cannot decide it, because a developer's run does not know that
 * `prod` is one.
 *
 * An unrelated `config/app-extra.php` next to `config/app.php` is excluded too,
 * so `doctor` names every excluded file.
 *
 * @internal
 */
final class EnvironmentLayer
{
    private function __construct(
        public readonly string $path,
        public readonly string $basePath,
        public readonly string $suffix,
    ) {
    }

    /**
     * Which of these files are environment layers of another one among them. The
     * file with the shortest name never is one, so at least one base file remains.
     *
     * @param array<array-key,string> $paths every file one base pattern matched
     *
     * @return array<string,self> keyed by the layer's own path
     */
    public static function within(array $paths): array
    {
        // Flipped so a sibling can be looked up by name rather than searched
        // for: the rule asks about a candidate once per dash in every basename.
        $matched = array_flip($paths);

        $layers = [];
        foreach ($paths as $path) {
            $layer = self::of($path, $matched);

            if ($layer instanceof self) {
                $layers[$path] = $layer;
            }
        }

        return $layers;
    }

    /**
     * @param array<string,array-key> $matched every matched path, as a key
     */
    private static function of(string $path, array $matched): ?self
    {
        $basename = basename($path);
        $dot = strpos($basename, '.');
        $candidate = $dot === false ? $basename : substr($basename, 0, $dot);
        $found = null;

        while (($dash = strrpos($candidate, '-')) !== false && $dash > 0) {
            $candidate = substr($candidate, 0, $dash);
            $found = self::withStem($path, $candidate, $matched) ?? $found;
        }

        return $found;
    }

    /**
     * @param array<string,array-key> $matched
     */
    private static function withStem(string $path, string $stem, array $matched): ?self
    {
        $basename = basename($path);
        $directory = substr($path, 0, strlen($path) - strlen($basename));
        $suffixStart = strlen($stem) + 1;

        foreach (self::extensionStarts($basename, $suffixStart) as $extensionStart) {
            $sibling = $directory . $stem . substr($basename, $extensionStart);
            if (isset($matched[$sibling])) {
                return new self($path, $sibling, substr($basename, $suffixStart, $extensionStart - $suffixStart));
            }
        }

        return null;
    }

    /**
     * @return iterable<int>
     */
    private static function extensionStarts(string $basename, int $after): iterable
    {
        while (($dot = strpos($basename, '.', $after)) !== false) {
            yield $dot;
            $after = $dot + 1;
        }

        yield strlen($basename);
    }
}
