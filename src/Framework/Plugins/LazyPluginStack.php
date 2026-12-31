<?php

declare(strict_types=1);

namespace Gacela\Framework\Plugins;

use ArrayIterator;
use Gacela\Container\ContainerInterface;
use Gacela\Framework\Exception\PluginStackException;
use Traversable;

use function array_key_exists;
use function class_exists;
use function count;

/**
 * Default {@see PluginStack}: resolves each entry through the container on
 * first access and keeps the instance.
 *
 * @template TPlugin of object
 *
 * @implements PluginStack<TPlugin>
 */
final class LazyPluginStack implements PluginStack
{
    /**
     * The container builds an entry bound as a factory again on every read, but
     * iterating a stack twice must yield the same plugins.
     *
     * @var array<int, TPlugin>
     */
    private array $resolved = [];

    /**
     * @param class-string<TPlugin> $contract
     * @param list<class-string<TPlugin>> $plugins
     */
    public function __construct(
        private readonly string $contract,
        private readonly array $plugins,
        private readonly ContainerInterface $container,
    ) {
    }

    /**
     * @return list<TPlugin>
     */
    public function all(): array
    {
        $all = [];

        foreach (array_keys($this->plugins) as $position) {
            $all[] = $this->at($position);
        }

        return $all;
    }

    /**
     * @return Traversable<int, TPlugin>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->all());
    }

    public function count(): int
    {
        return count($this->plugins);
    }

    public function isEmpty(): bool
    {
        return $this->plugins === [];
    }

    /**
     * @return TPlugin
     */
    private function at(int $position): object
    {
        if (array_key_exists($position, $this->resolved)) {
            return $this->resolved[$position];
        }

        $className = $this->plugins[$position];
        // The container answers `null` for a missing class, and the contract
        // check below would report that as "does not implement".
        if (!class_exists($className)) {
            throw PluginStackException::classDoesNotExist($className, $this->contract);
        }

        $instance = $this->container->get($className);

        // Checked on first resolve, because a class name in `gacela.php` is only
        // a string until it is loaded. Without it, the consumer would fail with a
        // TypeError far from the line that registered the plugin.
        if (!$instance instanceof $this->contract) {
            throw PluginStackException::doesNotImplementContract($className, $this->contract);
        }

        return $this->resolved[$position] = $instance;
    }
}
