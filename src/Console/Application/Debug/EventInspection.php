<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use Gacela\StaticAnalysis\ShortName;

use function array_sum;
use function count;

/**
 * One event class, and what listens to it.
 */
final class EventInspection
{
    /**
     * @param class-string          $className
     * @param string                $group                the namespace under `Gacela\Framework\Event\`, e.g. `ClassResolver\Cache`; a project event carries its own namespace in full
     * @param bool                  $isAbstract           a target listeners can be registered against, never itself dispatched
     * @param bool                  $isHotPath            dispatched on every warm resolve
     * @param array<class-string, int> $matchedTargets    registered target => how many listeners it carries, for the targets that cover this event
     * @param int                   $genericListenerCount registerGenericListener() callables, which cover every event
     * @param EventSource           $source               who declared it: the framework, or the application
     * @param list<string>          $attributeListeners   the `#[AsListener]` methods that cover it, as `Class::method()`
     */
    public function __construct(
        public readonly string $className,
        public readonly string $group,
        public readonly bool $isAbstract,
        public readonly bool $isHotPath,
        public readonly array $matchedTargets,
        public readonly int $genericListenerCount,
        public readonly EventSource $source,
        public readonly array $attributeListeners = [],
    ) {
    }

    public function shortName(): string
    {
        return ShortName::of($this->className);
    }

    public function specificListenerCount(): int
    {
        return array_sum($this->matchedTargets);
    }

    public function listenerCount(): int
    {
        return $this->specificListenerCount() + $this->genericListenerCount + count($this->attributeListeners);
    }

    /**
     * Something listens to this event, and the event can be dispatched. An abstract
     * event matches its own registration but is never dispatched; each concrete event
     * below it is counted instead.
     */
    public function isWatched(): bool
    {
        return !$this->isAbstract && $this->listenerCount() > 0;
    }
}
