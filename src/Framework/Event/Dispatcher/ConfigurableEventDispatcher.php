<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Dispatcher;

use function is_a;

/**
 * @psalm-type SpecificListenersMap = array<class-string, list<callable>>
 * @psalm-type SpecificListenerList = list<array{0: class-string, 1: callable}>
 */
final class ConfigurableEventDispatcher implements EventDispatcherInterface
{
    /** @var list<callable> */
    private array $genericListeners = [];

    /**
     * In registration order across every target. Grouped by target, a parent-class
     * listener registered last could run before a concrete one registered first.
     *
     * @var SpecificListenerList
     */
    private array $specificListeners = [];

    /**
     * What runs for a concrete event class, worked out once and kept.
     *
     * @var array<class-string, list<callable>>
     */
    private array $applicableListeners = [];

    /**
     * Adds to the listeners already registered, so merging two setups keeps both.
     *
     * @param list<callable> $genericListeners
     */
    public function registerGenericListeners(array $genericListeners): void
    {
        foreach ($genericListeners as $listener) {
            $this->genericListeners[] = $listener;
        }

        $this->applicableListeners = [];
    }

    /**
     * The listener runs for that event class and for every event that extends or
     * implements it.
     *
     * @param class-string $event
     */
    public function registerSpecificListener(string $event, callable $listener): void
    {
        $this->specificListeners[] = [$event, $listener];

        $this->applicableListeners = [];
    }

    /**
     * Every dispatch site asks this before creating its event, so it is answered
     * from a memo with one array lookup.
     */
    public function hasListeners(string $eventClass): bool
    {
        return ($this->applicableListeners[$eventClass] ??= $this->resolveListenersFor($eventClass)) !== [];
    }

    public function dispatch(object $event): void
    {
        $listeners = $this->applicableListeners[$event::class] ??= $this->resolveListenersFor($event::class);

        foreach ($listeners as $listener) {
            $listener($event);
        }
    }

    /**
     * Takes the class name, because the event may never be created.
     *
     * @param class-string $eventClass
     *
     * @return list<callable>
     */
    private function resolveListenersFor(string $eventClass): array
    {
        $listeners = $this->genericListeners;

        foreach ($this->specificListeners as [$target, $listener]) {
            if (is_a($eventClass, $target, true)) {
                $listeners[] = $listener;
            }
        }

        return $listeners;
    }
}
