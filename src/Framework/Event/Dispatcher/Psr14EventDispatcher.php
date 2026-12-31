<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Dispatcher;

use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;

/**
 * Gacela's dispatcher, seen as a PSR-14 one, for a library that type-hints
 * `Psr\EventDispatcher\EventDispatcherInterface`. The opposite of
 * {@see PsrEventDispatcherAdapter}.
 *
 * ```php
 * $psr = new Psr14EventDispatcher(Config::getInstance()->getSetupGacela()->getEventDispatcher());
 * $library = new SomeLibrary($psr);
 * ```
 *
 * `ConfigurableEventDispatcher` does not implement PSR-14 itself, because its
 * `dispatch()` does not return the event.
 */
final class Psr14EventDispatcher implements PsrEventDispatcherInterface
{
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Returns the event it was given, as PSR-14 requires.
     *
     * It is not dispatched when `hasListeners()` says no, or when it arrives already
     * stopped. A listener cannot stop it for Gacela's other listeners.
     */
    public function dispatch(object $event): object
    {
        if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
            return $event;
        }

        if ($this->dispatcher->hasListeners($event::class)) {
            $this->dispatcher->dispatch($event);
        }

        return $event;
    }
}
