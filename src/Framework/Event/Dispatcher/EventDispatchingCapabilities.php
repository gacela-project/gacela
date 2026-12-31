<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Dispatcher;

use Gacela\Framework\Event\GacelaEventInterface;

/**
 * How the framework dispatches: a static call to {@see EventDispatcherProvider},
 * because these classes build the injection and cannot use it.
 *
 * @internal An application dispatches its own events through
 *   `getProvidedDependency(EventDispatcherInterface::class)`, see `docs/events.md`.
 */
trait EventDispatchingCapabilities
{
    /**
     * Guard every dispatchEvent() call with this check so the event object
     * is only allocated when a listener is actually registered for it.
     *
     * @param class-string<GacelaEventInterface> $eventClass
     */
    private static function shouldDispatch(string $eventClass): bool
    {
        return EventDispatcherProvider::get()->hasListeners($eventClass);
    }

    private static function dispatchEvent(GacelaEventInterface $event): void
    {
        EventDispatcherProvider::get()->dispatch($event);
    }
}
