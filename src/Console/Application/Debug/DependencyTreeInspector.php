<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use Gacela\Container\DependencyNode as ContainerDependencyNode;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Exception\GacelaNotBootstrappedException;
use Gacela\Framework\Gacela;

use function class_exists;

/**
 * Reports the transitive dependencies of a class, as a flat list and as a tree.
 * It asks the container, so bindings and attributes are accounted for, while
 * {@see ConstructorInspector} reads one level of type hints.
 */
final class DependencyTreeInspector
{
    /**
     * @param class-string $className
     */
    public function inspect(string $className): DependencyTreeInspection
    {
        $container = $this->container();
        if (!$container instanceof Container) {
            return new DependencyTreeInspection($className, [], containerAvailable: false);
        }

        $bindings = $container->getBindings();
        $graph = $container->dependencyGraph($className);

        $nodes = [];
        foreach ($graph->flatten() as $dependency) {
            $nodes[] = new DependencyNode($dependency, $this->classify($container, $bindings, $dependency));
        }

        return new DependencyTreeInspection(
            $className,
            $nodes,
            $this->toTree($container, $bindings, $graph->children),
        );
    }

    /**
     * The root itself is dropped: it is not one of its own dependencies.
     *
     * @param array<string, class-string|callable|object> $bindings
     * @param list<ContainerDependencyNode> $children
     *
     * @return list<DependencyTreeNode>
     */
    private function toTree(Container $container, array $bindings, array $children): array
    {
        $nodes = [];

        foreach ($children as $child) {
            $nodes[] = new DependencyTreeNode(
                $child->className,
                $child->parameter,
                $this->classify($container, $bindings, $child->className),
                $this->toTree($container, $bindings, $child->children),
                $child->repeated,
            );
        }

        return $nodes;
    }

    /**
     * The caller reads the bindings map once and passes it, because every read
     * merges the maps of all parent containers.
     *
     * @param array<string, class-string|callable|object> $bindings
     */
    private function classify(Container $container, array $bindings, string $id): ProvisionStatus
    {
        if (isset($bindings[$id])) {
            return ProvisionStatus::Binding;
        }

        // Not has(), which is true of anything instantiable and so cannot tell
        // a stored instance from a class nobody registered.
        if ($container->provides($id)) {
            return ProvisionStatus::Instance;
        }

        return class_exists($id)
            ? ProvisionStatus::Autowired
            : ProvisionStatus::Unresolvable;
    }

    private function container(): ?Container
    {
        try {
            return Gacela::container();
        } catch (GacelaNotBootstrappedException) {
            return null;
        }
    }
}
