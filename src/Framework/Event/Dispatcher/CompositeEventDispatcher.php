<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Dispatcher;

/**
 * The listeners the configuration registered and a dispatcher the application
 * supplied, as one dispatcher. The configured listeners run first.
 */
final class CompositeEventDispatcher implements EventDispatcherInterface
{
    public function __construct(
        private readonly EventDispatcherInterface $configured,
        private readonly EventDispatcherInterface $supplied,
    ) {
    }

    /**
     * Every dispatch site asks this before creating its event, so it is true when
     * either side would act.
     */
    public function hasListeners(string $eventClass): bool
    {
        if ($this->configured->hasListeners($eventClass)) {
            return true;
        }

        return $this->supplied->hasListeners($eventClass);
    }

    /**
     * `docs/events.md` promises that a supplied dispatcher which returns false from
     * `hasListeners()` receives nothing, so it is asked again here.
     */
    public function dispatch(object $event): void
    {
        $this->configured->dispatch($event);

        if ($this->supplied->hasListeners($event::class)) {
            $this->supplied->dispatch($event);
        }
    }
}
