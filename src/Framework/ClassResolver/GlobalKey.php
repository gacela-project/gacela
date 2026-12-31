<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver;

use function sprintf;

final class GlobalKey
{
    /** @var array<string,string> */
    private static array $cache = [];

    /**
     * Every entry depends on the declared suffixes, so whoever changes those calls
     * this. Checking on each lookup would slow down the hottest path in resolution.
     *
     * @internal
     */
    public static function resetCache(): void
    {
        self::$cache = [];
    }

    /**
     * Unify the keys for the class resolver.
     */
    public static function fromClassName(string $fullClassName): string
    {
        if (isset(self::$cache[$fullClassName])) {
            return self::$cache[$fullClassName];
        }

        $normalized = ltrim($fullClassName, '\\');
        if (!str_contains($normalized, '\\')) {
            return self::$cache[$fullClassName] = '\\' . $normalized;
        }

        preg_match('~(?<pre_namespace>.*)\\\(?<resolvable_type>.*)~', $fullClassName, $matches);

        $resolvableType = ResolvableType::fromClassName($matches['resolvable_type'] ?? '');

        if ($resolvableType->moduleName() === '' || self::isCustomDeclaredClass($matches['pre_namespace'] ?? '', $resolvableType)) {
            return self::$cache[$fullClassName] = sprintf('\\%s', ltrim($fullClassName, '\\'));
        }

        self::$cache[$fullClassName] = sprintf(
            '\\%s\\%s',
            ltrim($matches['pre_namespace'] ?? '', '\\'),
            $resolvableType->resolvableType(),
        );

        return self::$cache[$fullClassName];
    }

    private static function isCustomDeclaredClass(string $namespace, ResolvableType $type): bool
    {
        if (isset(ResolvableTypes::BUILT_IN[$type->resolvableType()])) {
            return false;
        }

        $namespaceParts = explode('\\', $namespace);

        return $type->moduleName() !== array_pop($namespaceParts);
    }

}
