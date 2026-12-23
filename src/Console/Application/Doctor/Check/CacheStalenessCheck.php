<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Closure;
use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;
use Gacela\Framework\ClassResolver\Cache\ClassNamePhpCache;
use Gacela\Framework\ClassResolver\Cache\CustomServicesPhpCache;
use Gacela\Framework\Config\MergedConfigCache;
use ReflectionClass;

use function sprintf;

final class CacheStalenessCheck implements HealthCheck
{
    /** @var Closure(string):?string */
    private readonly Closure $sourceFileResolver;

    /**
     * @param null|Closure(string):?string $sourceFileResolver resolves a class-name to its source file path
     * @param null|MergedConfigCache $mergedConfigCache the merged-config cache to check, when there is one
     * @param list<string> $mergedConfigSources every file that contributes to the merged config
     */
    public function __construct(
        private readonly string $cacheDir,
        ?Closure $sourceFileResolver = null,
        private readonly string $appRootDir = '',
        private readonly ?MergedConfigCache $mergedConfigCache = null,
        private readonly array $mergedConfigSources = [],
        private readonly string $classNameFingerprint = '',
    ) {
        $this->sourceFileResolver = $sourceFileResolver ?? static function (string $className): ?string {
            if (!ScannedClass::exists($className)) {
                return null;
            }

            $file = (new ReflectionClass($className))->getFileName();

            return $file === false ? null : $file;
        };
    }

    public function name(): string
    {
        return 'cache staleness';
    }

    public function run(): CheckResult
    {
        if ($this->cacheDir === '' || !is_dir($this->cacheDir)) {
            return CheckResult::ok($this->name(), 'no cache directory — nothing to check');
        }

        [$classStale, $classMissing] = $this->resolvedClassStaleness();
        [$mergedStale, $mergedMissing] = $this->mergedConfigStaleness();

        $stale = [...$classStale, ...$mergedStale];
        $missing = [...$classMissing, ...$mergedMissing];

        if ($stale === [] && $missing === []) {
            return CheckResult::ok($this->name(), 'all cache entries are fresh');
        }

        $details = [
            ...array_map(static fn (string $entry): string => 'stale: ' . $entry, $stale),
            ...array_map(static fn (string $entry): string => 'missing source: ' . $entry, $missing),
        ];

        return CheckResult::warn(
            $this->name(),
            $details,
            'run `vendor/bin/gacela cache:clear && vendor/bin/gacela cache:warm` to rebuild',
        );
    }

    /**
     * The caches that map a key to a class name, checked against the file each
     * class is declared in.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function resolvedClassStaleness(): array
    {
        $stale = [];
        $missing = [];

        // The class-name file carries the current bootstrap's fingerprint
        // (#681), injected by the composition root; the custom-services file
        // is bootstrap-independent and does not.
        $files = [
            ClassNamePhpCache::FILENAME => $this->classNameFingerprint,
            CustomServicesPhpCache::FILENAME => '',
        ];

        foreach ($files as $filename => $fingerprint) {
            $cacheFile = AbstractPhpFileCache::absoluteFilename($this->cacheDir, $filename, $this->appRootDir, $fingerprint);
            if (!is_file($cacheFile)) {
                continue;
            }

            $cacheMtime = (int) filemtime($cacheFile);
            /** @var array<string,string> $entries */
            $entries = FileCache::readArray($cacheFile) ?? [];

            foreach ($entries as $cacheKey => $className) {
                $source = ($this->sourceFileResolver)($className);
                if ($source === null) {
                    $missing[] = sprintf('%s → %s (source file not found)', $cacheKey, $className);
                    continue;
                }

                if (!is_file($source)) {
                    $missing[] = sprintf('%s → %s (%s)', $cacheKey, $className, $source);
                    continue;
                }

                if ((int) filemtime($source) > $cacheMtime) {
                    $stale[] = sprintf('%s → %s', $cacheKey, $className);
                }
            }
        }

        return [$stale, $missing];
    }

    /**
     * The merged configuration cache keeps serving values after a source config
     * file changes, so it can be stale while every class-name entry above is
     * fresh — which is how doctor came to report "all cache entries are fresh"
     * on a stale configuration.
     *
     * The sources are the ones `ConfigLoader` itself would read, so the base
     * patterns, the environment patterns and the local overrides are all
     * covered without this check re-deriving any paths of its own.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function mergedConfigStaleness(): array
    {
        if (!$this->mergedConfigCache instanceof MergedConfigCache || !$this->mergedConfigCache->exists()) {
            return [[], []];
        }

        $cacheMtime = (int) filemtime($this->mergedConfigCache->filename());

        $stale = [];
        $missing = [];

        foreach ($this->mergedConfigSources as $source) {
            if (!is_file($source)) {
                $missing[] = 'merged config ← ' . $source;
                continue;
            }

            if ((int) filemtime($source) > $cacheMtime) {
                $stale[] = 'merged config ← ' . $source;
            }
        }

        return [$stale, $missing];
    }
}
