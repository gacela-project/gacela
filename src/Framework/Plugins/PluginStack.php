<?php

declare(strict_types=1);

namespace Gacela\Framework\Plugins;

use Countable;
use IteratorAggregate;

/**
 * Every implementation of one interface, in declaration order, typed. An entry
 * that does not implement the interface is refused.
 *
 * Use a {@see HandlerRegistry} for one implementation per key, and a tag
 * (`GacelaConfig::tag()`) for an untyped group.
 *
 * Declared in `gacela.php` with `addPluginStack()` and frozen after boot. Each
 * entry is autowired.
 *
 * @template TPlugin of object
 *
 * @extends IteratorAggregate<int, TPlugin>
 */
interface PluginStack extends IteratorAggregate, Countable
{
    /**
     * @return list<TPlugin>
     */
    public function all(): array;

    public function isEmpty(): bool;
}
