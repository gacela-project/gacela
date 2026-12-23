<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use Gacela\Framework\Bootstrap\SetupGacelaInterface;
use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\Config\Schema\ConfigSchema;
use Gacela\Framework\Config\Schema\ConfigSchemaViolation;
use Gacela\Framework\Event\Config\ConfigInitializedEvent;
use Gacela\Framework\Event\Config\ConfigKeyNotFoundEvent;
use Gacela\Framework\Event\Config\ConfigKeyReadEvent;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Event\Dispatcher\EventDispatcherProvider;
use Gacela\Framework\Event\Dispatcher\EventDispatchingCapabilities;
use Gacela\Framework\Exception\ConfigException;
use Gacela\Framework\Exception\GacelaNotBootstrappedException;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_replace;
use function count;
use function debug_backtrace;
use function function_exists;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function str_ends_with;
use function strval;
use function time;

use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const DEBUG_BACKTRACE_PROVIDE_OBJECT;

final class Config implements ConfigInterface
{
    use EventDispatchingCapabilities;

    private static ?self $instance = null;

    private ?ConfigFactory $configFactory = null;

    private ?string $appRootDir = null;

    /** @var array<array-key,mixed> */
    private array $config = [];

    // A separate flag, because a legitimately empty merged config is still "initialized";
    // keying off $config === [] re-ran the full init() on every access in that case.
    private bool $initialized = false;

    private ?string $cacheDir = null;

    private ?ConfigSchema $configSchema = null;

    private function __construct(
        private readonly SetupGacelaInterface $setup,
    ) {
    }

    public static function createWithSetup(SetupGacelaInterface $setup): self
    {
        return self::useInstance(new self($setup));
    }

    /**
     * Puts back a config that {@see resetInstance()} dropped, so the
     * `gacela.php` it has read already is not read again.
     *
     * @internal
     */
    public static function useInstance(self $config): self
    {
        $setup = $config->setup;
        self::$instance = $config;
        EventDispatcherProvider::setResolver(static fn (): EventDispatcherInterface => $setup->getEventDispatcher());

        return $config;
    }

    /**
     * @throws GacelaNotBootstrappedException if Gacela has not been bootstrapped yet
     */
    public static function getInstance(): self
    {
        if (!self::$instance instanceof self) {
            throw new GacelaNotBootstrappedException();
        }

        return self::$instance;
    }

    /**
     * @internal
     */
    public static function resetInstance(): void
    {
        self::$instance = null;
        EventDispatcherProvider::reset();
    }

    public static function getEventDispatcher(): EventDispatcherInterface
    {
        return EventDispatcherProvider::get();
    }

    /**
     * @throws ConfigException
     */
    public function get(string $key, mixed $default = self::DEFAULT_CONFIG_VALUE): mixed
    {
        if (!$this->initialized) {
            $this->init();
        }

        if (self::shouldDispatch(ConfigKeyReadEvent::class)) {
            self::dispatchEvent(new ConfigKeyReadEvent($key));
        }

        if ($default !== self::DEFAULT_CONFIG_VALUE && !$this->hasKey($key)) {
            $this->notifyKeyNotFound($key);

            return $default;
        }

        if (!$this->hasKey($key)) {
            $this->notifyKeyNotFound($key);

            throw $this->keyNotFound($key);
        }

        return $this->config[$key];
    }

    /**
     * @throws ConfigException
     */
    public function getString(string $key, ?string $default = null): string
    {
        if (!$this->initialized) {
            $this->init();
        }

        if (!array_key_exists($key, $this->config)) {
            if ($default !== null) {
                return $default;
            }

            throw $this->keyNotFound($key);
        }

        $value = $this->config[$key];
        if (!is_string($value)) {
            throw ConfigException::invalidType($key, 'string', get_debug_type($value));
        }

        return $value;
    }

    /**
     * @throws ConfigException
     */
    public function getInt(string $key, ?int $default = null): int
    {
        if (!$this->initialized) {
            $this->init();
        }

        if (!array_key_exists($key, $this->config)) {
            if ($default !== null) {
                return $default;
            }

            throw $this->keyNotFound($key);
        }

        $value = $this->config[$key];
        if (!is_int($value)) {
            throw ConfigException::invalidType($key, 'int', get_debug_type($value));
        }

        return $value;
    }

    /**
     * Accepts an int value via lossless numeric widening (e.g. 42 -> 42.0).
     *
     * @throws ConfigException
     */
    public function getFloat(string $key, ?float $default = null): float
    {
        if (!$this->initialized) {
            $this->init();
        }

        if (!array_key_exists($key, $this->config)) {
            if ($default !== null) {
                return $default;
            }

            throw $this->keyNotFound($key);
        }

        $value = $this->config[$key];
        if (is_int($value)) {
            return (float) $value;
        }

        if (!is_float($value)) {
            throw ConfigException::invalidType($key, 'float', get_debug_type($value));
        }

        return $value;
    }

    /**
     * @throws ConfigException
     */
    public function getBool(string $key, ?bool $default = null): bool
    {
        if (!$this->initialized) {
            $this->init();
        }

        if (!array_key_exists($key, $this->config)) {
            if ($default !== null) {
                return $default;
            }

            throw $this->keyNotFound($key);
        }

        $value = $this->config[$key];
        if (!is_bool($value)) {
            throw ConfigException::invalidType($key, 'bool', get_debug_type($value));
        }

        return $value;
    }

    /**
     * @param array<array-key,mixed>|null $default
     *
     * @throws ConfigException
     *
     * @return array<array-key,mixed>
     */
    public function getArray(string $key, ?array $default = null): array
    {
        if (!$this->initialized) {
            $this->init();
        }

        if (!array_key_exists($key, $this->config)) {
            if ($default !== null) {
                return $default;
            }

            throw $this->keyNotFound($key);
        }

        $value = $this->config[$key];
        if (!is_array($value)) {
            throw ConfigException::invalidType($key, 'array', get_debug_type($value));
        }

        return $value;
    }

    /**
     * Return the effective merged configuration (all sources combined).
     *
     * @throws ConfigException
     *
     * @return array<array-key,mixed>
     */
    public function getAllValues(): array
    {
        if (!$this->initialized) {
            $this->init();
        }

        return $this->config;
    }

    /**
     * Force loading all config values in memory.
     *
     * @throws ConfigException
     */
    public function init(): void
    {
        $this->configFactory = null;

        // Assemble the config file now rather than at the first resolution:
        // assembling is what declares the project's resolvable kinds, and code
        // that runs before any resolution -- a test installing a double -- must
        // already see them. On the warm merged-config-cache path nothing else
        // assembles during bootstrap at all, so this is the only thing that
        // makes a declared kind exist there. Memoized, so the resolver that
        // would have triggered it later pays nothing.
        $this->getFactory()->createGacelaFileConfig();

        // Declared defaults come first: a key a source provides is that
        // source's, and a key nobody provides is the declaration's.
        // Replaced, not spread: a spread renumbers an int key such as '404'.
        $this->config = array_replace(
            $this->configSchema()->defaults(),
            $this->loadMergedConfigValues(),
            $this->setup->getConfigKeyValues(),
        );

        $this->initialized = true;

        if ($this->setup->shouldValidateConfigSchemaOnBoot()) {
            $this->assertConfigMatchesSchema();
        }

        if (self::shouldDispatch(ConfigInitializedEvent::class)) {
            self::dispatchEvent(new ConfigInitializedEvent(count($this->config)));
        }
    }

    /**
     * What the application declared its configuration should contain.
     *
     * Built once and kept: `validate:config`, `doctor` and `debug:config` all
     * ask the same question of the same declaration.
     */
    public function configSchema(): ConfigSchema
    {
        return $this->configSchema ??= ConfigSchema::fromArray($this->setup->getConfigSchema());
    }

    /**
     * Every declared key the merged configuration does not satisfy.
     *
     * @return list<ConfigSchemaViolation>
     */
    public function configSchemaViolations(): array
    {
        return $this->configSchema()->violations($this->getAllValues());
    }

    /**
     * @internal persist the merged file-based config values to disk so future
     *           bootstraps skip globbing and parsing configuration files. The
     *           file is trusted, like any deploy artifact, until the next
     *           `cache:warm` or `cache:clear`; a cache written on a miss
     *           instead checks its sources on every hit, and so does this one
     *           with `enableVerifiedConfigCacheWarm()` on
     *
     * @throws ConfigException
     */
    public function writeMergedConfigCache(): string
    {
        $cache = $this->createMergedConfigCache();
        $loader = $this->getFactory()->createConfigLoader();
        $gacelaConfigFile = $this->getFactory()->createGacelaFileConfig();

        if (!$gacelaConfigFile->isWarmedConfigCacheVerified()) {
            $cache->writeTrusted($loader->loadAll());

            return $cache->filename();
        }

        [$merged, $sources] = $this->loadWithSourceStamps($loader);
        if (ConfigSourceStamps::couldMissAChange($sources, time())) {
            // A file touched this second could change again unseen. Nothing is
            // left, not even an older trusted file, so the next bootstrap writes
            // it. This file only: the other regions' caches are still good.
            FileCache::discardForWrite($cache->filename());
        } else {
            $cache->writeVerified($merged, ConfigLoader::declarationSignatureOf($gacelaConfigFile), $sources);
        }

        return $cache->filename();
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function clearMergedConfigCache(): array
    {
        return $this->createMergedConfigCache()->clear();
    }

    /**
     * @internal
     */
    public function mergedConfigCacheFilename(): string
    {
        return $this->createMergedConfigCache()->filename();
    }

    public function setAppRootDir(string $dir): self
    {
        $trimmed = rtrim($dir, DIRECTORY_SEPARATOR);
        $this->appRootDir = $trimmed === '' || preg_match('/^[A-Za-z]:$/', $trimmed) === 1 ? $dir : $trimmed;

        if ($this->appRootDir === '' || $this->appRootDir === '0') {
            $this->appRootDir = getcwd() ?: '';
        }

        return $this;
    }

    public function getAppRootDir(): string
    {
        return $this->appRootDir ?? getcwd() ?: '';
    }

    public function getCacheDir(): string
    {
        if ($this->cacheDir !== null) {
            return $this->cacheDir;
        }

        // Trimmed before it is stored, not on the way out: the memoized field is
        // what every call after the first returns, so trimming the return value
        // normalized the path for exactly one caller and left the rest with the
        // raw one -- which they then concatenated onto, producing `dir//file`.
        $this->cacheDir = rtrim(
            getenv('GACELA_CACHE_DIR') ?: $this->getDefaultCacheDir(),
            '/\\',
        );

        return $this->cacheDir;
    }

    /**
     * @internal
     */
    public function getFactory(): ConfigFactory
    {
        if (!$this->configFactory instanceof ConfigFactory) {
            $this->configFactory = new ConfigFactory(
                $this->getAppRootDir(),
                $this->setup,
                // A closure, so asking is what materializes it: an application
                // with nothing to discover must not end up with a cache
                // directory it never writes to.
                fn (): string => $this->getCacheDir(),
            );
        }

        return $this->configFactory;
    }

    public function getSetupGacela(): SetupGacelaInterface
    {
        return $this->setup;
    }

    public function hasKey(string $key): bool
    {
        return array_key_exists($key, $this->config);
    }

    /**
     * The merged-config cache this configuration reads and writes.
     *
     * Public because `doctor` reports on that file and used to build its own
     * from the same three ingredients. Two places deciding a cache identity is
     * how a checker ends up reporting on a file nothing writes -- and the
     * identity is about to grow (#675), which is exactly when a second
     * spelling starts to drift.
     *
     * @internal
     */
    public function mergedConfigCache(): MergedConfigCache
    {
        return $this->createMergedConfigCache();
    }

    /**
     * Every "key not found" carries the keys that do exist, so a typo can be
     * answered with the name that was meant.
     *
     * Routed through one method because the six typed getters each raise this
     * independently, and the suggestion was previously absent from all of them:
     * `ConfigException::keyNotFound()` has always taken the available keys and
     * has always been handed none, leaving `Did you mean?` unreachable for
     * config while the identical machinery worked for services. A seventh
     * getter cannot now forget them.
     */
    private function keyNotFound(string $key): ConfigException
    {
        return ConfigException::keyNotFound($key, $this->readerClass(), array_map(strval(...), array_keys($this->config)), $this->getAppRootDir());
    }

    /**
     * The class that asked, read from the stack so that a read that finds its
     * key pays nothing for it. A module Config forwards each getter to the one
     * of the same name here; anything else read the project config directly.
     */
    private function readerClass(): string
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 4);
        if (!isset($frames[2], $frames[3]['object'])) {
            return self::class;
        }

        return $frames[3]['function'] === $frames[2]['function'] ? get_debug_type($frames[3]['object']) : self::class;
    }

    /**
     * @throws ConfigException
     */
    private function assertConfigMatchesSchema(): void
    {
        $violations = $this->configSchema()->violations($this->config);
        if ($violations === []) {
            return;
        }

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = $violation->message;
        }

        throw ConfigException::schemaViolations($messages);
    }

    private function notifyKeyNotFound(string $key): void
    {
        if (self::shouldDispatch(ConfigKeyNotFoundEvent::class)) {
            self::dispatchEvent(new ConfigKeyNotFoundEvent($key));
        }
    }

    /**
     * @throws ConfigException
     *
     * @return array<string,mixed>
     */
    private function loadMergedConfigValues(): array
    {
        if (!$this->setup->isFileCacheEnabled()) {
            return $this->loadAllConfigValues();
        }

        $cache = $this->createMergedConfigCache();
        $signature = fn (): string => ConfigLoader::declarationSignatureOf($this->getFactory()->createGacelaFileConfig());

        $cached = $cache->exists() ? $cache->loadIfCurrent($signature) : null;
        if ($cached !== null) {
            return $cached;
        }

        // Auto-warm on a miss, or when a source changed, so later bootstraps
        // skip re-globbing config files; best-effort, and an empty merged
        // config is not worth caching. Not while a source was touched this
        // second: its stamp could not tell a further change in the same second.
        [$merged, $sources] = $this->loadWithSourceStamps($this->getFactory()->createConfigLoader());
        if ($merged !== [] && !ConfigSourceStamps::couldMissAChange($sources, time())) {
            $cache->writeVerified($merged, $signature(), $sources);
        }

        return $merged;
    }

    /**
     * The merged values, and stamps of what they were read from.
     *
     * Stamped before reading, so a file written between the two is newer than
     * its stamp and rebuilds the cache next time, rather than old values being
     * stored under new stamps. For the same reason nothing remembered may
     * answer for the files: the glob memo is dropped, and OPcache, which with
     * `validate_timestamps` can serve a config file compiled before the edit
     * for `revalidate_freq` seconds, is told to recompile them. Only a miss
     * pays for this.
     *
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    private function loadWithSourceStamps(ConfigLoader $loader): array
    {
        PathFinder::resetCache();
        $sources = ConfigSourceStamps::of($loader->watchedPaths());
        $this->recompileOnNextInclude(array_keys($sources));

        return [$loader->loadAll(), $sources];
    }

    /**
     * Untested here on purpose: OPcache is off in the CLI the suite runs in,
     * so `opcache_invalidate()` has nothing to drop there.
     *
     * @infection-ignore-all
     *
     * @param list<string> $paths
     */
    private function recompileOnNextInclude(array $paths): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }

        foreach ($paths as $path) {
            if (str_ends_with($path, '.php')) {
                @opcache_invalidate($path, true);
            }
        }
    }

    private function createMergedConfigCache(): MergedConfigCache
    {
        return new MergedConfigCache(
            $this->getCacheDir(),
            AppEnv::current(),
            $this->getAppRootDir(),
            // The tuple names the file. Without it two regions of one
            // application share a cache and silently serve each other.
            $this->getFactory()->dimensions()->values(),
        );
    }

    private function getDefaultCacheDir(): string
    {
        $cacheDir = $this->setup->getFileCacheDirectory();
        if ($cacheDir === '') {
            return $this->getAppRootDir() . DIRECTORY_SEPARATOR . '.gacela' . DIRECTORY_SEPARATOR . 'cache';
        }

        $appRoot = $this->getAppRootDir();

        if (preg_match('#^[A-Za-z]:[\\\\/]#', $cacheDir) === 1) {
            return $cacheDir;
        }

        if ($cacheDir[0] === '/' || $cacheDir[0] === '\\') {
            if ($cacheDir === $appRoot
                || str_starts_with($cacheDir, $appRoot . '/')
                || str_starts_with($cacheDir, $appRoot . '\\')
            ) {
                return $cacheDir;
            }

            return $appRoot . $cacheDir;
        }

        return $appRoot . DIRECTORY_SEPARATOR . $cacheDir;
    }

    /**
     * @return array<string,mixed>
     */
    private function loadAllConfigValues(): array
    {
        return $this->getFactory()
            ->createConfigLoader()
            ->loadAll();
    }
}
