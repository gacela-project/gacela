<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use Gacela\Framework\Cache\GlobLiteral;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigItem;

use function array_map;
use function array_merge;
use function array_replace;
use function array_values;
use function count;
use function dirname;
use function max;
use function preg_match;
use function serialize;
use function sha1;
use function str_contains;
use function str_starts_with;
use function strpbrk;

final class ConfigLoader
{
    /** @var array<string,array<string,mixed>> */
    private array $cachedConfigs = [];

    public function __construct(
        private readonly GacelaConfigFileInterface $gacelaConfigFile,
        private readonly PathFinderInterface $pathFinder,
        private readonly PathNormalizerInterface $pathNormalizer,
    ) {
    }

    /**
     * Merge layer by layer across every config item, not item by item: all base
     * files, then each environment and dimension layer, then the local files.
     *
     * @return array<string,mixed>
     */
    public function loadAll(): array
    {
        $allConfigs = [];
        $configItems = $this->gacelaConfigFile->getConfigItems();
        $layersByItem = array_map($this->layersOf(...), $configItems);

        $layerCount = max([0, ...array_map(count(...), $layersByItem)]);

        for ($layer = 0; $layer < $layerCount; ++$layer) {
            foreach ($configItems as $index => $configItem) {
                foreach ($layersByItem[$index][$layer] ?? [] as $absolutePath) {
                    $allConfigs[] = $this->readConfigWithCache($absolutePath, $configItem);
                }
            }
        }

        // The read cache reads a local file once even when a pattern above
        // also matched it; merged again here, it still overrides them.
        foreach ($configItems as $configItem) {
            $allConfigs[] = $this->readConfigWithCache(
                $this->pathNormalizer->normalizePathLocal($configItem),
                $configItem,
            );
        }

        // array_replace, not array_merge: PHP stores a key such as '404' as an
        // int, and array_merge would renumber it rather than let it override.
        return array_replace([], ...$allConfigs);
    }

    /**
     * Every file `loadAll()` would read, in the order it reads them, so `doctor`
     * can compare the merged-config cache against its sources.
     *
     * @return list<string>
     */
    public function sourceFiles(): array
    {
        $files = [];

        foreach ($this->gacelaConfigFile->getConfigItems() as $configItem) {
            foreach ($this->filesOf($configItem) as $absolutePath) {
                $files[] = $absolutePath;
            }

            // Unlike the patterns, the local path is not globbed, so it is only
            // a source when it is actually there.
            $local = $this->pathNormalizer->normalizePathLocal($configItem);
            if (is_file($local)) {
                $files[] = $local;
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Everything whose change can change what `loadAll()` returns: each file it
     * reads, the directories each declared pattern globs (so a file added or
     * removed counts), the nearest literal one above them (so a new
     * subdirectory counts), and the local override's directory (so creating it
     * later counts).
     *
     * Duplicates are harmless, since stamps are keyed by path.
     *
     * @return list<string>
     */
    public function watchedPaths(): array
    {
        $paths = $this->sourceFiles();

        foreach ($this->gacelaConfigFile->getConfigItems() as $configItem) {
            $pattern = $this->pathNormalizer->normalizePathPattern($configItem);
            $paths[] = $this->nearestLiteralDirectory($pattern);

            foreach ($this->pathFinder->matchingPattern(dirname($pattern)) as $directory) {
                $paths[] = $directory;
            }

            // An undeclared local path normalizes to the app root itself, whose
            // directory is the root's parent: nothing to watch.
            if ($configItem->pathLocal() !== '') {
                $paths[] = dirname($this->pathNormalizer->normalizePathLocal($configItem));
            }
        }

        foreach ($this->gacelaConfigFile->getConfigCacheWatchPaths() as $watched) {
            $pattern = $this->watchPattern($watched);

            // A missing plain path has an empty stamp, so creating it counts. Its
            // directory is not watched: that is often the root, where any cache or
            // dotfile written would count as a change. A glob's directory is.
            $escapedRoot = !$this->isAbsolute($watched);
            if (!$this->hasPattern($pattern, $escapedRoot)) {
                $paths[] = $escapedRoot ? GlobLiteral::unescape($pattern) : $pattern;
                continue;
            }

            foreach ($this->pathFinder->matchingPattern($pattern) as $match) {
                $paths[] = $match;
            }

            $paths[] = $this->nearestLiteralDirectory($pattern, $escapedRoot);
        }

        return $paths;
    }

    /**
     * The declared config paths and watched paths: changing them changes the merged
     * config even when every file is untouched. Static so a cache hit can ask it
     * without building a loader.
     */
    public static function declarationSignatureOf(GacelaConfigFileInterface $gacelaConfigFile): string
    {
        return sha1(serialize([
            array_map(
                static fn (GacelaConfigItem $item): array => [$item->path(), $item->pathLocal(), $item->reader()::class],
                $gacelaConfigFile->getConfigItems(),
            ),
            $gacelaConfigFile->getConfigCacheWatchPaths(),
        ]));
    }

    /**
     * The files the base patterns matched and the base layer does not read.
     * `doctor` reports them, because the rule only looks at filenames and may
     * exclude a file that is not meant for an environment.
     *
     * @see EnvironmentLayer for the rule and why the declared alphabet cannot answer it
     *
     * @return list<EnvironmentLayer>
     */
    public function excludedEnvironmentLayers(): array
    {
        $layers = [];

        foreach ($this->gacelaConfigFile->getConfigItems() as $configItem) {
            foreach (EnvironmentLayer::within($this->basePatternMatches($configItem)) as $path => $layer) {
                $layers[$path] = $layer;
            }
        }

        return array_values($layers);
    }

    /**
     * The distinct base patterns this project declared.
     *
     * @return list<string>
     */
    public function declaredPatterns(): array
    {
        $patterns = [];

        foreach ($this->gacelaConfigFile->getConfigItems() as $configItem) {
            $pattern = $this->pathNormalizer->normalizePathPattern($configItem);

            if ($pattern !== '') {
                $patterns[] = $pattern;
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * The declared config paths that matched no file at all, such as a typo.
     *
     * Only the base pattern of each item: an environment file is expected to be
     * missing wherever it does not apply.
     *
     * @return list<string>
     */
    public function patternsMatchingNothing(): array
    {
        $unmatched = [];

        foreach ($this->gacelaConfigFile->getConfigItems() as $configItem) {
            $pattern = $this->pathNormalizer->normalizePathPattern($configItem);

            if ($pattern !== '' && $this->baseLayerFiles($configItem) === []) {
                $unmatched[] = $pattern;
            }
        }

        return array_values(array_unique($unmatched));
    }

    /**
     * Every file one config item contributes, in the order they are merged.
     *
     * @return list<string>
     */
    private function filesOf(GacelaConfigItem $configItem): array
    {
        return array_merge(...$this->layersOf($configItem));
    }

    /**
     * The base layer first, then one list per environment or dimension layer.
     *
     * @return non-empty-list<list<string>>
     */
    private function layersOf(GacelaConfigItem $configItem): array
    {
        $layers = [$this->baseLayerFiles($configItem)];

        foreach ($this->pathNormalizer->normalizePathPatternsWithSuffixes($configItem) as $pattern) {
            $layers[] = array_values($this->pathFinder->matchingPattern($pattern));
        }

        return $layers;
    }

    /**
     * What the base pattern matched, less the environment layers among it.
     *
     * @return list<string>
     */
    private function baseLayerFiles(GacelaConfigItem $configItem): array
    {
        // Globbed once, because this runs on every bootstrap.
        $matches = $this->basePatternMatches($configItem);
        $layers = EnvironmentLayer::within($matches);

        return array_values(array_filter(
            $matches,
            static fn (string $absolutePath): bool => !isset($layers[$absolutePath]),
        ));
    }

    /**
     * Not re-indexed: no caller reads the keys.
     *
     * @return array<array-key,string>
     */
    private function basePatternMatches(GacelaConfigItem $configItem): array
    {
        return $this->pathFinder->matchingPattern(
            $this->pathNormalizer->normalizePathPattern($configItem),
        );
    }

    /**
     * A relative path is resolved against the root like a config path. An absolute
     * one is taken as it is, because the watched code can live outside the
     * application, in a global Composer install or a PHAR.
     */
    private function watchPattern(string $watched): string
    {
        if ($this->isAbsolute($watched)) {
            return $watched;
        }

        return $this->pathNormalizer->normalizePathPattern(new GacelaConfigItem($watched));
    }

    /**
     * A unix root, a windows drive, a UNC share, or a stream wrapper.
     */
    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1
            || str_contains($path, '://');
    }

    private function hasPattern(string $pattern, bool $escapedRoot): bool
    {
        return $escapedRoot ? GlobLiteral::hasPattern($pattern) : strpbrk($pattern, '*?[{') !== false;
    }

    private function nearestLiteralDirectory(string $pattern, bool $escapedRoot = true): string
    {
        $directory = dirname($pattern);

        while ($this->hasPattern($directory, $escapedRoot) && dirname($directory) !== $directory) {
            $directory = dirname($directory);
        }

        return $escapedRoot ? GlobLiteral::unescape($directory) : $directory;
    }

    /**
     * @return array<string,mixed>
     */
    private function readConfigWithCache(string $absolutePath, GacelaConfigItem $configItem): array
    {
        // Key by reader too: different config items may point to the same
        // path with different readers, which must not share a cache entry.
        $cacheKey = spl_object_id($configItem->reader()) . '|' . $absolutePath;

        if (!isset($this->cachedConfigs[$cacheKey])) {
            $this->cachedConfigs[$cacheKey] = $configItem->reader()->read($absolutePath);
        }

        return $this->cachedConfigs[$cacheKey];
    }
}
