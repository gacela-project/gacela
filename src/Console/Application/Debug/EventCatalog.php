<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use FilesystemIterator;
use Gacela\Framework\Event\GacelaEventInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

use function class_exists;
use function dirname;
use function in_array;
use function is_a;
use function sort;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strrpos;
use function substr;
use function usort;

use const DIRECTORY_SEPARATOR;

/**
 * Every event Gacela can dispatch, and what listens to it. Read from the event
 * directory, so a new event is included on its own.
 *
 * {@see eventClasses()} returns only the framework's events, because
 * `EventCatalogDocsTest` compares it with `docs/events.md`. The application's
 * come from {@see \Gacela\Console\Domain\ProjectEvents\ProjectEventFinder} and
 * are passed to {@see inspect()}.
 *
 * @psalm-type AttributeListener = array{0: class-string, 1: string}
 */
final class EventCatalog
{
    private const string EVENT_NAMESPACE = 'Gacela\\Framework\\Event\\';

    private const string EVENT_FILE_SUFFIX = 'Event.php';

    /**
     * The events dispatched on every warm resolve, where a listener costs the most.
     *
     * `EventHotPathDocsTest` checks this list against the "Hot path" column in
     * `docs/events.md`.
     *
     * @var list<string>
     */
    private const array HOT_PATH_EVENTS = [
        self::EVENT_NAMESPACE . 'Attribute\\CacheableHitEvent',
        self::EVENT_NAMESPACE . 'Attribute\\CacheableMissEvent',
        self::EVENT_NAMESPACE . 'ClassResolver\\Cache\\ClassNameCacheCachedEvent',
        self::EVENT_NAMESPACE . 'ClassResolver\\Cache\\CustomServicesCacheCachedEvent',
        self::EVENT_NAMESPACE . 'ClassResolver\\ClassNameFinder\\ClassNameCachedFoundEvent',
        self::EVENT_NAMESPACE . 'ClassResolver\\ResolvedClassCachedEvent',
        self::EVENT_NAMESPACE . 'Config\\ConfigKeyReadEvent',
        self::EVENT_NAMESPACE . 'Container\\ServiceResolvedEvent',
    ];

    /**
     * @return list<string>
     */
    public static function hotPathEvents(): array
    {
        return self::HOT_PATH_EVENTS;
    }

    /**
     * Every `*Event.php` under the framework's event directory, found from the
     * installed package, so it also works from `vendor/bin/gacela`.
     *
     * @return list<class-string>
     */
    public function eventClasses(): array
    {
        $root = $this->eventDirectory();
        $classes = [];

        foreach ($this->entriesUnder($root) as $file) {
            if (!str_ends_with($file->getFilename(), self::EVENT_FILE_SUFFIX)) {
                continue;
            }

            $class = $this->classNameOf($root, $file->getPathname());

            if (!is_a($class, GacelaEventInterface::class, true)) {
                continue;
            }

            $classes[] = $class;
        }

        // Sorted so two runs of one project agree, and so a namespace's events
        // come out together.
        sort($classes);

        return $classes;
    }

    /**
     * @param list<class-string>  $eventClasses           what {@see eventClasses()} found
     * @param array<class-string, int> $specificListenerCounts registered target => how many listeners it carries
     * @param int                 $genericListenerCount   registerGenericListener() callables
     * @param list<class-string>  $projectEventClasses    what the application declared, from
     *   {@see \Gacela\Console\Domain\ProjectEvents\ProjectEventFinder}
     * @param list<AttributeListener> $attributeListeners each `#[AsListener]` method's
     *   event and its `Class::method()` name. Matched against the project's events only: a
     *   module's dispatcher serves them, and the framework's dispatch sites never do
     *
     * @return list<EventInspection>
     */
    public function inspect(
        array $eventClasses,
        array $specificListenerCounts,
        int $genericListenerCount,
        array $projectEventClasses = [],
        array $attributeListeners = [],
    ): array {
        $inspections = [];

        foreach ($eventClasses as $eventClass) {
            $inspections[] = $this->inspectOne(
                $eventClass,
                EventSource::Framework,
                $specificListenerCounts,
                $genericListenerCount,
            );
        }

        foreach ($projectEventClasses as $eventClass) {
            $inspections[] = $this->inspectOne(
                $eventClass,
                EventSource::Project,
                $specificListenerCounts,
                $genericListenerCount,
                $this->attributeListenersCovering($eventClass, $attributeListeners),
            );
        }

        // Source first, so the framework's events and the project's stay apart,
        // then by group. Sorting by class name would split `ClassResolver` around
        // its own subdirectories.
        usort(
            $inspections,
            static fn (EventInspection $a, EventInspection $b): int => [$a->source->order(), $a->group, $a->shortName()]
                <=> [$b->source->order(), $b->group, $b->shortName()],
        );

        return $inspections;
    }

    /**
     * @param class-string $eventClass
     * @param array<class-string, int> $specificListenerCounts
     * @param list<string> $attributeListeners
     */
    private function inspectOne(
        string $eventClass,
        EventSource $source,
        array $specificListenerCounts,
        int $genericListenerCount,
        array $attributeListeners = [],
    ): EventInspection {
        return new EventInspection(
            $eventClass,
            $this->groupOf($eventClass, $source),
            $this->isAbstract($eventClass),
            in_array($eventClass, self::HOT_PATH_EVENTS, true),
            $this->targetsCovering($eventClass, $specificListenerCounts),
            $genericListenerCount,
            $source,
            $attributeListeners,
        );
    }

    /**
     * @param list<AttributeListener> $attributeListeners
     *
     * @return list<string>
     */
    private function attributeListenersCovering(string $eventClass, array $attributeListeners): array
    {
        $covering = [];
        foreach ($attributeListeners as [$target, $listener]) {
            if (is_a($eventClass, $target, true)) {
                $covering[] = $listener;
            }
        }

        return $covering;
    }

    /**
     * The dispatcher's own rule: a listener covers an event when the event is that
     * class or descends from it.
     *
     * @param array<class-string, int> $specificListenerCounts
     *
     * @return array<class-string, int>
     */
    private function targetsCovering(string $eventClass, array $specificListenerCounts): array
    {
        $covering = [];

        foreach ($specificListenerCounts as $target => $count) {
            if (is_a($eventClass, $target, true)) {
                $covering[$target] = $count;
            }
        }

        return $covering;
    }

    /**
     * The namespace below `Gacela\Framework\Event\`, empty for an event directly in
     * it. A project's event is grouped by its full namespace, which shows the module
     * it belongs to.
     */
    private function groupOf(string $eventClass, EventSource $source): string
    {
        $relative = $source === EventSource::Framework
            ? substr($eventClass, strlen(self::EVENT_NAMESPACE))
            : $eventClass;

        $position = strrpos($relative, '\\');

        return $position === false ? '' : substr($relative, 0, $position);
    }

    private function isAbstract(string $eventClass): bool
    {
        return class_exists($eventClass) && (new ReflectionClass($eventClass))->isAbstract();
    }

    private function eventDirectory(): string
    {
        $file = (new ReflectionClass(GacelaEventInterface::class))->getFileName();

        // getFileName() is false only for an internal class.
        return dirname((string)$file);
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function entriesUnder(string $root): iterable
    {
        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        return $files;
    }

    /**
     * @return class-string
     */
    private function classNameOf(string $root, string $path): string
    {
        $relative = substr($path, strlen($root) + 1, -strlen('.php'));

        /** @var class-string $class */
        $class = self::EVENT_NAMESPACE . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

        return $class;
    }
}
