<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap;

use Gacela\Framework\Event\Dispatcher\CompositeEventDispatcher;
use Gacela\Framework\Event\Dispatcher\ConfigurableEventDispatcher;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Event\Dispatcher\NullEventDispatcher;

/**
 * The one place a dispatcher is derived from a setup.
 */
final class SetupEventDispatcher
{
    public static function getDispatcher(SetupGacela $setupGacela): EventDispatcherInterface
    {
        $supplied = $setupGacela->getSuppliedEventDispatcher();

        if (!$setupGacela->canCreateEventDispatcher()) {
            // `disableEventListeners()` only governs the dispatcher Gacela would
            // build, not a supplied one.
            return $supplied ?? new NullEventDispatcher();
        }

        $configured = new ConfigurableEventDispatcher();
        $configured->registerGenericListeners($setupGacela->getGenericListeners() ?? []);

        foreach ($setupGacela->getSpecificListenerList() ?? [] as [$event, $listener]) {
            $configured->registerSpecificListener($event, $listener);
        }

        if (!$supplied instanceof EventDispatcherInterface) {
            return $configured;
        }

        return new CompositeEventDispatcher($configured, $supplied);
    }
}
