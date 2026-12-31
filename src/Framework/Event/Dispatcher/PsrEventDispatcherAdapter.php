<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Dispatcher;

use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;

/**
 * A PSR-14 dispatcher, seen as a Gacela one, so `setEventDispatcher()` accepts
 * the bus a host application already has. {@see Psr14EventDispatcher} goes the
 * other way.
 *
 * The interfaces stay apart because PSR-14's `dispatch()` returns the event and
 * Gacela's returns nothing.
 *
 * `hasListeners()` is always true: PSR-14 cannot say what is subscribed, and
 * `false` would drop every event without a message. The cost is one event
 * object per dispatch. For a narrower answer, implement
 * `EventDispatcherInterface` directly.
 */
final class PsrEventDispatcherAdapter implements EventDispatcherInterface
{
    public function __construct(
        private readonly PsrEventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * The dispatcher an application supplied, as a Gacela one. A class that
     * implements both interfaces is not wrapped, because it answers
     * `hasListeners()` itself.
     */
    public static function wrap(EventDispatcherInterface|PsrEventDispatcherInterface $dispatcher): EventDispatcherInterface
    {
        return $dispatcher instanceof EventDispatcherInterface
            ? $dispatcher
            : new self($dispatcher);
    }

    public function hasListeners(string $eventClass): bool
    {
        return true;
    }

    /**
     * PSR-14 returns the event, possibly another object. Gacela's interface returns
     * nothing, so it is dropped.
     */
    public function dispatch(object $event): void
    {
        $this->dispatcher->dispatch($event);
    }
}
