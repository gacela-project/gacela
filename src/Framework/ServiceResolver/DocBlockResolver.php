<?php

declare(strict_types=1);

namespace Gacela\Framework\ServiceResolver;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFacade;
use Gacela\Framework\AbstractFactory;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;
use Gacela\Framework\ClassResolver\Cache\CacheInterface;
use Gacela\Framework\ClassResolver\DocBlockService\DocBlockParser;
use Gacela\Framework\ClassResolver\DocBlockService\MissingClassDefinitionException;
use Gacela\Framework\ClassResolver\DocBlockService\UseBlockParser;
use ReflectionClass;

use function class_exists;
use function interface_exists;
use function ltrim;
use function sprintf;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * @psalm-type PillarReference = array{class-string, string}
 */
final class DocBlockResolver
{
    /** The three pillars a name can claim, and the base each one has to extend. */
    private const SPECIAL_RESOLVABLE_TYPES = [
        'Facade' => AbstractFacade::class,
        'Factory' => AbstractFactory::class,
        'Config' => AbstractConfig::class,
    ];

    private const string FALLBACK_DEPRECATION = "Gacela: %s::%s() was resolved from %s. This fallback is deprecated and will be removed in 3.0. Declare it with #[ServiceMap(method: '%s', className: \\%s::class)] instead.";

    private const string DEFAULT_CONFIG_DEPRECATION = "Gacela: %s::getConfig() names no Config class, so an empty one is used. This is deprecated and will throw in 3.0. Name your class with #[ServiceMap(method: 'getConfig', className: YourConfig::class)].";

    /** @var array<string,string> [fileName => fileContent] */
    private static array $fileContentCache = [];

    /** @var array<string,array<string,string>> [callerClass][method] => strategy already reported */
    private static array $warned = [];

    /**
     * The normalization takes up to three `is_a()` class lookups per call, and its
     * answer cannot change.
     *
     * @var array<string,string> [className => normalized resolvable type]
     */
    private static array $normalizedTypes = [];

    /** @var array<class-string, array<string, PillarReference|false|null>> */
    private static array $concretePillars = [];

    /**
     * @param class-string $callerClass
     */
    private function __construct(private readonly string $callerClass)
    {
    }

    /**
     * @param class-string $callerClass
     *
     * @return PillarReference|null
     */
    public static function concretePillarFor(string $callerClass, string $method): ?array
    {
        $pillar = self::$concretePillars[$callerClass][$method] ??= self::findConcretePillar($callerClass, $method);

        return $pillar === false ? null : $pillar;
    }

    public static function fromCaller(object $caller): self
    {
        return new self($caller::class);
    }

    /**
     * @param class-string $callerClass
     */
    public static function fromClassName(string $callerClass): self
    {
        return new self($callerClass);
    }

    public static function resetCache(): void
    {
        self::$normalizedTypes = [];
    }

    public function getDocBlockResolvable(string $method): DocBlockResolvable
    {
        $className = $this->getClassName($method);
        $resolvableType = $this->normalizeResolvableType($className);

        return new DocBlockResolvable($className, $resolvableType);
    }

    /**
     * @return class-string
     */
    private function getClassName(string $method): string
    {
        $cacheKey = $this->generateCacheKey($method);
        $cache = ServiceResolverCache::getCacheInstance();

        if (!$cache->has($cacheKey) || !$this->isStillTrue($cache, $cacheKey, $method)) {
            $className = $this->getClassFromDoc($method);
            $cache->put($cacheKey, $className);
        }

        return $cache->get($cacheKey);
    }

    /**
     * A persisted answer outlives the line it was read from: map the accessor to
     * another class, deploy without clearing the cache, and the old service keeps
     * answering. Comparing the attribute costs one read per process. A docblock
     * would have to be parsed again, so there only a missing class counts.
     */
    private function isStillTrue(CacheInterface $cache, string $cacheKey, string $method): bool
    {
        if (!$cache instanceof AbstractPhpFileCache) {
            return true;
        }

        $cached = $cache->get($cacheKey);
        $declared = ServiceMapAccessors::classNameFor(ReflectionClassPool::get($this->callerClass), $method);

        return $declared === null ? class_exists($cached) || interface_exists($cached, false) : $declared === $cached;
    }

    private function generateCacheKey(string $method): string
    {
        return sprintf('%s::%s', $this->callerClass, $method);
    }

    /**
     * @return class-string
     */
    private function getClassFromDoc(string $method): string
    {
        $reflectionClass = ReflectionClassPool::get($this->callerClass);

        $className = ServiceMapAccessors::classNameFor($reflectionClass, $method);
        if ($className !== null) {
            return $className;
        }

        $className = $this->searchClassOverDocBlock($reflectionClass, $method);

        // The parser answers with a base class when the docblock names none.
        if ($className === AbstractFactory::class) {
            return $className;
        }

        if ($className === AbstractConfig::class) {
            $this->triggerOnce($method, 'default', sprintf(self::DEFAULT_CONFIG_DEPRECATION, $this->callerClass));

            return $className;
        }

        if (class_exists($className)) {
            $this->triggerFallbackDeprecation($method, '@method docblock', $className);

            return $className;
        }

        $className = $this->searchClassOverUseStatements($reflectionClass, $className);
        if (class_exists($className)) {
            $this->triggerFallbackDeprecation($method, "the file's use statements", $className);

            return $className;
        }

        if ($method === 'getFactory') {
            return AbstractFactory::class;
        }

        throw MissingClassDefinitionException::missingDefinition($this->callerClass, $method, $className);
    }

    /**
     * Resolving a pillar from a `@method` docblock, or by scanning the caller's
     * `use` statements, is deprecated. Declare the pillar with `#[ServiceMap]`
     * instead.
     *
     * Fires on a cold resolve only. Run `gacela cache:clear` (or develop with the
     * file cache off) to surface every occurrence.
     */
    private function triggerFallbackDeprecation(string $method, string $strategy, string $className): void
    {
        $this->triggerOnce(
            $method,
            $strategy,
            // The use-statement scan returns a leading `\` and the docblock branch
            // does not.
            sprintf(
                self::FALLBACK_DEPRECATION,
                $this->callerClass,
                $method,
                $strategy,
                $method,
                ltrim($className, '\\'),
            ),
        );
    }

    /**
     * Once per caller and method for the life of the process, or every cache reset
     * would repeat the notice.
     */
    private function triggerOnce(string $method, string $strategy, string $message): void
    {
        if (isset(self::$warned[$this->callerClass][$method])) {
            return;
        }

        self::$warned[$this->callerClass][$method] = $strategy;

        trigger_error($message, E_USER_DEPRECATED);
    }

    /**
     * @param ReflectionClass<object> $reflectionClass
     */
    private function searchClassOverDocBlock(ReflectionClass $reflectionClass, string $method): string
    {
        $docBlock = $reflectionClass->getDocComment();
        if ($docBlock === false) {
            return '';
        }

        return (new DocBlockParser())->getClassFromMethod($docBlock, $method);
    }

    /**
     * Look the uses, to find the fully-qualified class name for the className.
     *
     * @param ReflectionClass<object> $reflectionClass
     */
    private function searchClassOverUseStatements(ReflectionClass $reflectionClass, string $className): string
    {
        $fileName = $reflectionClass->getFileName();
        if ($fileName === false) {
            return '';
        }

        if (!isset(self::$fileContentCache[$fileName])) {
            $content = file_get_contents($fileName);
            if ($content === false) {
                return '';
            }

            self::$fileContentCache[$fileName] = $content;
        }

        $phpFile = self::$fileContentCache[$fileName];

        return (new UseBlockParser())->getUseStatement($className, $phpFile);
    }

    /**
     * @param class-string $callerClass
     *
     * @return PillarReference|false|null
     */
    private static function findConcretePillar(string $callerClass, string $method): array|false|null
    {
        $className = ServiceMapAccessors::classNameFor(ReflectionClassPool::get($callerClass), $method);
        if ($className === null) {
            return false;
        }

        foreach (self::SPECIAL_RESOLVABLE_TYPES as $kind => $baseClass) {
            if (is_a($className, $baseClass, true)) {
                return ReflectionClassPool::get($className)->isAbstract() ? false : [$className, $kind];
            }
        }

        return self::isDefined($className) ? false : null;
    }

    private static function isDefined(string $className): bool
    {
        return class_exists($className, false) || interface_exists($className, false) || trait_exists($className, false);
    }

    /**
     * Which resolver answers for this class: one of the three pillars, or the
     * class's own short name for everything else.
     *
     * The name alone is not enough: `FakeConfigurationLoader` contains `Config` but
     * is not one, and the pillar resolver would return a stand-in for it. The name
     * may contain the word anywhere, as in `FacadeModuleB`.
     */
    private function normalizeResolvableType(string $resolvableType): string
    {
        return self::$normalizedTypes[$resolvableType] ??= $this->computeResolvableType($resolvableType);
    }

    private function computeResolvableType(string $resolvableType): string
    {
        /** @var non-empty-list<string> $resolvableTypeParts */
        $resolvableTypeParts = explode('\\', $resolvableType);
        $result = end($resolvableTypeParts);

        foreach (self::SPECIAL_RESOLVABLE_TYPES as $specialName => $pillar) {
            if (str_contains($result, $specialName) && is_a($resolvableType, $pillar, true)) {
                return $specialName;
            }
        }

        return $result;
    }
}
