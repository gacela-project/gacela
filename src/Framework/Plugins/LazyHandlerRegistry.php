<?php

declare(strict_types=1);

namespace Gacela\Framework\Plugins;

use Gacela\Container\ContainerInterface;
use Gacela\Framework\Exception\HandlerRegistryException;
use OutOfBoundsException;

use function array_key_exists;
use function array_keys;
use function implode;
use function sprintf;

/**
 * Default {@see HandlerRegistry} that resolves handlers through the container
 * on first access and caches the resulting instance.
 *
 * @template THandler of object
 * @template TKey of string|int
 *
 * @implements HandlerRegistry<THandler, TKey>
 */
final class LazyHandlerRegistry implements HandlerRegistry
{
    /**
     * The container builds a handler bound as a factory again on every read, but a
     * key must resolve to one handler for the registry's lifetime.
     *
     * @var array<string|int, object>
     */
    private array $resolved = [];

    /**
     * @param array<TKey, class-string<THandler>> $handlers
     */
    public function __construct(
        private readonly array $handlers,
        private readonly ContainerInterface $container,
    ) {
    }

    public function get(string|int $key): object
    {
        if (array_key_exists($key, $this->resolved)) {
            /** @var THandler */
            return $this->resolved[$key];
        }

        if (!array_key_exists($key, $this->handlers)) {
            throw new OutOfBoundsException(sprintf(
                'No handler registered for key "%s". Known keys: %s',
                (string) $key,
                $this->handlers === [] ? '(none)' : implode(', ', array_map(
                    static fn (string|int $k): string => (string) $k,
                    array_keys($this->handlers),
                )),
            ));
        }

        $className = $this->handlers[$key];
        $this->ensureHandlerClassExists($key, $className);

        /** @var THandler $instance */
        $instance = $this->container->get($className);
        $this->resolved[$key] = $instance;

        return $instance;
    }

    public function has(string|int $key): bool
    {
        return array_key_exists($key, $this->handlers);
    }

    /**
     * @return list<TKey>
     */
    public function keys(): array
    {
        return array_keys($this->handlers);
    }

    private function ensureHandlerClassExists(string|int $key, string $className): void
    {
        if (!$this->container->has($className) && !class_exists($className) && !interface_exists($className, false)) {
            throw HandlerRegistryException::classDoesNotExist($key, $className);
        }
    }
}
