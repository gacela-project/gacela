<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use function array_map;

/**
 * One class in the dependency tree: which constructor parameter asked for it,
 * how deep it sits, and where a cycle closes. {@see DependencyNode} is the flat
 * form.
 */
final class DependencyTreeNode
{
    /**
     * @param string $className the concrete class, after bindings are resolved
     * @param string|null $parameter the constructor parameter this satisfies in its parent
     * @param list<DependencyTreeNode> $children one per constructor parameter that takes a class
     * @param bool $repeated the class is already its own ancestor here, so the
     *        graph was cut rather than recursed into
     *
     * No defaults: every node is built from a container graph node that always
     * has an answer for both, and a default nobody omits is a value no test can
     * reach
     */
    public function __construct(
        public readonly string $className,
        public readonly ?string $parameter,
        public readonly ProvisionStatus $status,
        public readonly array $children,
        public readonly bool $repeated,
    ) {
    }

    public function isProvided(): bool
    {
        return $this->status->isProvided();
    }

    /**
     * @return array{
     *     class: string,
     *     parameter: ?string,
     *     status: string,
     *     repeated: bool,
     *     children: list<array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'class' => $this->className,
            'parameter' => $this->parameter,
            'status' => $this->status->value,
            // The graph was cut here rather than recursed into, so an empty
            // `children` on a repeated node means "already drawn above".
            'repeated' => $this->repeated,
            'children' => array_map(static fn (self $child): array => $child->toArray(), $this->children),
        ];
    }
}
