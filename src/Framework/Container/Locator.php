<?php

declare(strict_types=1);

namespace Gacela\Framework\Container;

use Gacela\Container\Exception\DependencyNotFoundException;
use Gacela\Framework\ClassResolver\GlobalInstance\AnonymousGlobal;
use Gacela\Framework\Exception\ServiceNotFoundException;
use WeakMap;

/**
 * @internal
 */
final class Locator implements LocatorInterface
{
    private static ?Locator $instance = null;

    /**
     * One Locator per container. A single one bound to the first container it
     * met kept answering from it: an empty one when `Gacela::get()` ran before
     * bootstrap, the old one after a second bootstrap.
     *
     * @var WeakMap<Container, Locator>|null
     */
    private static ?WeakMap $byContainer = null;

    /** @var array<string, mixed> */
    private array $instanceCache = [];

    private function __construct(
        private readonly Container $container = new Container(),
    ) {
    }

    public static function resetInstance(): void
    {
        self::$instance = null;
        self::$byContainer = null;
    }

    /**
     * @template T
     *
     * @param class-string<T> $className
     *
     * @return T|null
     */
    public static function getSingleton(string $className, ?Container $container = null)
    {
        return self::getInstance($container)->get($className);
    }

    /**
     * Get a singleton from the container, throwing an exception if not found.
     * Use this when you expect the service to exist and want type-safe returns.
     *
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @throws ServiceNotFoundException
     *
     * @return T
     */
    public static function getRequiredSingleton(string $className, ?Container $container = null): object
    {
        return self::getInstance($container)->getRequired($className);
    }

    /**
     * Without a container, a standalone Locator over an empty one.
     */
    public static function getInstance(?Container $container = null): self
    {
        if (!$container instanceof Container) {
            if (!self::$instance instanceof self) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        if (!self::$byContainer instanceof WeakMap) {
            /** @var WeakMap<Container, Locator> $byContainer */
            $byContainer = new WeakMap();
            self::$byContainer = $byContainer;
        }

        $locator = self::$byContainer[$container] ?? null;
        if (!$locator instanceof self) {
            $locator = new self($container);
            self::$byContainer[$container] = $locator;
        }

        return $locator;
    }

    /**
     * @template T
     *
     * @param class-string<T> $className
     *
     * @return T|null
     */
    public function get(string $className)
    {
        if (isset($this->instanceCache[$className])) {
            /** @var T $instance */
            $instance = $this->instanceCache[$className];

            return $instance;
        }

        try {
            /** @var T|null $locatedInstance */
            $locatedInstance = AnonymousGlobal::getByClassName($className)
                ?? $this->container->get($className);
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            if ($this->container->missingClassBehind($className) === null) {
                throw $dependencyNotFoundException;
            }

            $locatedInstance = null;
        }

        $this->add($className, $locatedInstance);

        return $locatedInstance;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @throws ServiceNotFoundException
     *
     * @return T
     */
    public function getRequired(string $className): object
    {
        $instance = $this->get($className);

        if ($instance === null) {
            throw new ServiceNotFoundException($className, $this->knownServiceNames(), $this->container->missingClassBehind($className));
        }

        return $instance;
    }

    /**
     * @return list<string>
     */
    private function knownServiceNames(): array
    {
        $services = $this->container->getRegisteredServices();
        $bindingKeys = array_keys($this->container->getBindings());

        return array_map(strval(...), array_keys(array_flip([...$services, ...$bindingKeys])));
    }

    /**
     * @template T
     *
     * @param class-string<T> $key
     * @param T|null $value
     */
    private function add(string $key, mixed $value = null): void
    {
        $this->instanceCache[$key] = $value;
    }
}
