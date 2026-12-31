<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\PackageManifest;

use Gacela\Console\Domain\ComposerAutoload\Psr4Directory;

use function array_keys;
use function in_array;
use function is_array;
use function is_string;

/**
 * One `composer.json` the repository owns, reduced to what the check reads. An
 * import covered by `require` or by `suggest` is declared.
 */
final class ComposerPackage
{
    /**
     * @param array<string, string> $autoloadPrefixes psr-4/psr-0 prefix => relative directory
     * @param list<string> $required package names in `require`
     * @param list<string> $requiredForDev package names in `require-dev`
     * @param list<string> $suggested package names in `suggest`
     */
    private function __construct(
        public readonly string $name,
        public readonly string $rootDir,
        public readonly array $autoloadPrefixes,
        public readonly array $required,
        public readonly array $requiredForDev,
        public readonly array $suggested,
    ) {
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    public static function fromDecodedJson(array $decoded, string $rootDir): ?self
    {
        $name = $decoded['name'] ?? null;

        // A manifest without a name cannot be published, so it has no standalone
        // install to check.
        if (!is_string($name) || $name === '') {
            return null;
        }

        return new self(
            name: $name,
            rootDir: $rootDir,
            autoloadPrefixes: self::prefixesOf($decoded['autoload'] ?? null),
            required: self::keysOf($decoded['require'] ?? null),
            requiredForDev: self::keysOf($decoded['require-dev'] ?? null),
            suggested: self::keysOf($decoded['suggest'] ?? null),
        );
    }

    /**
     * Whether any section of the manifest names the given package, `require-dev`
     * included.
     *
     * Not a specific section: a package distributed as a phar, such as
     * phpstan/phpstan, declares no autoload prefix, so its classes may be attributed
     * to another package that publishes the namespace.
     */
    public function declares(string $packageName): bool
    {
        return in_array($packageName, $this->required, true)
            || in_array($packageName, $this->requiredForDev, true)
            || in_array($packageName, $this->suggested, true);
    }

    /**
     * The autoload prefixes a decoded manifest declares.
     *
     * Namespace ownership includes both psr-4 and psr-0 prefixes.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, string>
     */
    public static function autoloadPrefixesOf(array $decoded): array
    {
        return self::prefixesOf($decoded['autoload'] ?? null);
    }

    /**
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, string>
     */
    public static function psr4PrefixesOf(array $decoded): array
    {
        if (!isset($decoded['autoload']) || !is_array($decoded['autoload'])) {
            return [];
        }

        return self::prefixesOf(['psr-4' => $decoded['autoload']['psr-4'] ?? null]);
    }

    /**
     * The namespaces of the tests of a project.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return list<string>
     */
    public static function devPrefixesOf(array $decoded): array
    {
        return array_keys(self::prefixesOf($decoded['autoload-dev'] ?? null));
    }

    /**
     * Only `autoload`: `autoload-dev` is not installed for a consumer, so what is
     * reachable only from it cannot break a standalone install.
     *
     * @return array<string, string>
     */
    private static function prefixesOf(mixed $autoload): array
    {
        if (!is_array($autoload)) {
            return [];
        }

        $prefixes = [];

        foreach (['psr-4', 'psr-0'] as $standard) {
            $section = $autoload[$standard] ?? null;
            if (!is_array($section)) {
                continue;
            }

            /** @var mixed $directory */
            foreach ($section as $prefix => $directory) {
                if (is_string($prefix) && $prefix !== '') {
                    $prefixes[$prefix] ??= Psr4Directory::firstOf($directory);
                }
            }
        }

        return $prefixes;
    }

    /**
     * @return list<string>
     */
    private static function keysOf(mixed $section): array
    {
        if (!is_array($section)) {
            return [];
        }

        $names = [];

        foreach (array_keys($section) as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
