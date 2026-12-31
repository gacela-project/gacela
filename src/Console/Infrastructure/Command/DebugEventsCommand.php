<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Console\Application\Debug\EventCatalog;
use Gacela\Console\Application\Debug\EventInspection;
use Gacela\Console\Application\Debug\EventSource;
use Gacela\Console\ConsoleFacade;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Event\Dispatcher\EventDispatcherInterface;
use Gacela\Framework\Plugins\Membership\ListenerMember;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Gacela\StaticAnalysis\ShortName;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_keys;
use function array_map;
use function count;
use function max;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_repeat;
use function strlen;

/**
 * Lists every event Gacela can dispatch and those the application declares, what
 * listens to each, and which are on the hot path. A listener registered against a
 * parent class shows up at every event it covers.
 *
 * @method ConsoleFacade getFacade()
 *
 * @psalm-import-type AttributeListener from EventCatalog
 */
#[ServiceMap(method: 'getFacade', className: ConsoleFacade::class)]
final class DebugEventsCommand extends Command
{
    use ServiceResolverAwareTrait;

    protected function configure(): void
    {
        $this->setName('debug:events')
            ->setDescription('List every Gacela and project event, which have listeners, and which are on the hot path')
            ->setHelp($this->getHelpText())
            ->addArgument('filter', InputArgument::OPTIONAL, 'Only events whose class name contains this text', '')
            ->addOption('listened', 'l', InputOption::VALUE_NONE, 'Only events something listens to')
            ->addOption('json', 'j', InputOption::VALUE_NONE, 'Report as a JSON document instead of text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $filter = ConsoleInput::argument($input, 'filter');
        $listenedOnly = $input->getOption('listened') === true;
        $asJson = ConsoleInput::format($input) === 'json';

        $catalog = new EventCatalog();
        $inspections = $catalog->inspect(
            $catalog->eventClasses(),
            $this->specificListenerCounts(),
            $this->genericListenerCount(),
            $this->getFacade()->findProjectEventClasses(),
            $this->attributeListeners(),
        );

        $shown = $this->applyFilters($inspections, $filter, $listenedOnly);

        if ($asJson) {
            $output->writeln(ConsoleJson::encode($this->asDocument($inspections, $shown)));

            return Command::SUCCESS;
        }

        $this->writeText($output, $inspections, $shown, $filter, $listenedOnly);

        return Command::SUCCESS;
    }

    /**
     * @param list<EventInspection> $inspections
     *
     * @return list<EventInspection>
     */
    private function applyFilters(array $inspections, string $filter, bool $listenedOnly): array
    {
        $shown = [];

        foreach ($inspections as $inspection) {
            if ($filter !== '' && !str_contains($inspection->className, $filter)) {
                continue;
            }

            if ($listenedOnly && !$inspection->isWatched()) {
                continue;
            }

            $shown[] = $inspection;
        }

        return $shown;
    }

    /**
     * The summary counts the whole catalog, not the filtered view. `status` carries
     * the verdict, but the exit code does not follow it, because this command only
     * reports.
     *
     * @param list<EventInspection> $all
     * @param list<EventInspection> $shown
     *
     * @return array{
     *     status: 'ok'|'error',
     *     summary: array{
     *         events: int,
     *         projectEvents: int,
     *         withListeners: int,
     *         hotPath: int,
     *         listeners: int,
     *         genericListeners: int,
     *         listenersEnabled: bool,
     *         customDispatcher: ?string,
     *     },
     *     events: list<array{
     *         class: string,
     *         group: string,
     *         source: string,
     *         abstract: bool,
     *         hotPath: bool,
     *         listeners: int,
     *         targets: list<string>,
     *         attributeListeners: list<string>,
     *     }>,
     * }
     */
    private function asDocument(array $all, array $shown): array
    {
        $listeners = $this->specificListenerTotal() + $this->genericListenerCount();
        $listenersEnabled = $this->listenersEnabled();

        return [
            // Everything registered is inert while the switch is off, which is
            // the one state here worth a verdict rather than a number.
            'status' => $listenersEnabled ? 'ok' : 'error',
            'summary' => [
                'events' => count($all),
                'projectEvents' => count($this->projectOf($all)),
                'withListeners' => count($this->listenedOf($all)),
                'hotPath' => count($this->hotPathOf($all)),
                'listeners' => $listeners,
                'genericListeners' => $this->genericListenerCount(),
                'listenersEnabled' => $listenersEnabled,
                'customDispatcher' => $this->customDispatcherClass(),
            ],
            'events' => array_map(
                static fn (EventInspection $inspection): array => [
                    'class' => $inspection->className,
                    'group' => $inspection->group,
                    'source' => $inspection->source->value,
                    'abstract' => $inspection->isAbstract,
                    'hotPath' => $inspection->isHotPath,
                    'listeners' => $inspection->listenerCount(),
                    'targets' => array_keys($inspection->matchedTargets),
                    'attributeListeners' => $inspection->attributeListeners,
                ],
                $shown,
            ),
        ];
    }

    /**
     * @param list<EventInspection> $all
     * @param list<EventInspection> $shown
     */
    private function writeText(
        OutputInterface $output,
        array $all,
        array $shown,
        string $filter,
        bool $listenedOnly,
    ): void {
        ConsoleSection::title($output, 'Gacela events');

        if ($shown === []) {
            $output->writeln($this->nothingToShow($filter, $listenedOnly));
            $output->writeln('');

            return;
        }

        $width = $this->widestShortName($shown);
        $group = null;

        foreach ($shown as $inspection) {
            if ($inspection->group !== $group) {
                $group = $inspection->group;
                $output->writeln(sprintf('  <fg=green>%s</>', $group === '' ? 'Event' : $group));
            }

            $output->writeln('    ' . $this->formatEvent($inspection, $width));
        }

        $output->writeln('');
        $this->writeSummary($output, $all);
    }

    private function formatEvent(EventInspection $inspection, int $width): string
    {
        $marker = $inspection->isWatched() ? '<fg=green>●</>' : '<fg=default>○</>';
        $name = $inspection->shortName();
        $padding = str_repeat(' ', $width - strlen($name));

        // Trimmed: the source column is padded so the listener note lines up, and a
        // row with neither would end in spaces.
        return rtrim(sprintf(
            '%s %s%s %s%s',
            $marker,
            $name,
            $padding,
            $this->sourceColumn($inspection),
            $this->listenerNote($inspection),
        ));
    }

    /**
     * One column for both facts, because a project event is never on the hot path. A
     * project event is marked, because the namespace heading alone may not tell the
     * reader it is theirs.
     */
    private function sourceColumn(EventInspection $inspection): string
    {
        if ($inspection->isHotPath) {
            return '<fg=yellow>hot path</>';
        }

        if ($inspection->source === EventSource::Project) {
            return '<fg=magenta>project </>';
        }

        return '        ';
    }

    /**
     * Names the targets and not only their count: for an event covered by a
     * parent-class listener, no registration names this class.
     */
    private function listenerNote(EventInspection $inspection): string
    {
        if ($inspection->isAbstract) {
            return '  <fg=cyan>(a listener target, never dispatched)</>';
        }

        if (!$inspection->isWatched()) {
            return '';
        }

        $count = $inspection->listenerCount();
        $note = sprintf('  %d listener%s', $count, $count === 1 ? '' : 's');

        foreach (array_keys($inspection->matchedTargets) as $target) {
            $note .= sprintf(' <fg=cyan>via %s</>', ShortName::of($target));
        }

        foreach ($inspection->attributeListeners as $listener) {
            $note .= sprintf(' <fg=cyan>via #[AsListener] %s</>', ShortName::of($listener));
        }

        if ($inspection->genericListenerCount > 0) {
            $note .= ' <fg=cyan>via registerGenericListener()</>';
        }

        return $note;
    }

    /**
     * @param list<EventInspection> $all
     */
    private function writeSummary(OutputInterface $output, array $all): void
    {
        $listened = count($this->listenedOf($all));
        $project = count($this->projectOf($all));

        $output->writeln(sprintf(
            '<fg=cyan>Summary:</> %d events, %d with listeners, %d on the hot path',
            count($all),
            $listened,
            count($this->hotPathOf($all)),
        ));

        // Only when there are any: an application without events of its own needs no
        // line that is always zero.
        if ($project > 0) {
            $output->writeln(sprintf(
                '<fg=cyan>Of these:</> %d declared by this project',
                $project,
            ));
        }

        if (!$this->listenersEnabled()) {
            $output->writeln('<comment>disableEventListeners() is in effect, so none of these listeners runs.</comment>');
        }

        $customDispatcher = $this->customDispatcherClass();

        if ($customDispatcher !== null) {
            // A supplied dispatcher passes every event on, and this command cannot see
            // what listens there.
            $output->writeln(sprintf(
                '<comment>setEventDispatcher(%s) is in effect, so every event above also reaches it.</comment>',
                ShortName::of($customDispatcher),
            ));
        }

        $output->writeln('');
    }

    /**
     * Both messages cover the whole listing, the project's events included.
     */
    private function nothingToShow(string $filter, bool $listenedOnly): string
    {
        if ($listenedOnly) {
            return "  <comment>Nothing listens to any event, Gacela's or this project's.</comment>";
        }

        return sprintf('  <comment>No event contains "%s".</comment>', $filter);
    }

    /**
     * @param list<EventInspection> $inspections
     *
     * @return list<EventInspection>
     */
    private function listenedOf(array $inspections): array
    {
        $listened = [];

        foreach ($inspections as $inspection) {
            if ($inspection->isWatched()) {
                $listened[] = $inspection;
            }
        }

        return $listened;
    }

    /**
     * @param list<EventInspection> $inspections
     *
     * @return list<EventInspection>
     */
    private function projectOf(array $inspections): array
    {
        $project = [];

        foreach ($inspections as $inspection) {
            if ($inspection->source === EventSource::Project) {
                $project[] = $inspection;
            }
        }

        return $project;
    }

    /**
     * @param list<EventInspection> $inspections
     *
     * @return list<EventInspection>
     */
    private function hotPathOf(array $inspections): array
    {
        $hot = [];

        foreach ($inspections as $inspection) {
            if ($inspection->isHotPath) {
                $hot[] = $inspection;
            }
        }

        return $hot;
    }

    /**
     * @param list<EventInspection> $inspections
     */
    private function widestShortName(array $inspections): int
    {
        $width = 0;

        foreach ($inspections as $inspection) {
            $width = max($width, strlen($inspection->shortName()));
        }

        return $width;
    }

    /**
     * Read from the concrete setup, because the listener registry is not part of
     * `SetupGacelaInterface`.
     *
     * @return array<class-string, int>
     */
    private function specificListenerCounts(): array
    {
        $setup = Config::getInstance()->getSetupGacela();

        if (!$setup instanceof SetupGacela) {
            return [];
        }

        return array_map(
            count(...),
            $setup->getSpecificListeners() ?? [],
        );
    }

    /**
     * Read the way the runtime reads them, without writing the cache: this is
     * a report.
     *
     * @return list<AttributeListener>
     */
    private function attributeListeners(): array
    {
        return array_map(
            static fn (ListenerMember $member): array => [$member->event, sprintf('%s::%s()', $member->class, $member->method)],
            Container::attributeMembers(persist: false)->listeners,
        );
    }

    private function specificListenerTotal(): int
    {
        $total = 0;

        foreach ($this->specificListenerCounts() as $count) {
            $total += $count;
        }

        return $total;
    }

    private function genericListenerCount(): int
    {
        $setup = Config::getInstance()->getSetupGacela();

        if (!$setup instanceof SetupGacela) {
            return 0;
        }

        return count($setup->getGenericListeners() ?? []);
    }

    /**
     * The dispatcher the application supplied, if any. The configured listeners run,
     * and then the event goes on to it.
     *
     * @return class-string|null
     */
    private function customDispatcherClass(): ?string
    {
        $setup = Config::getInstance()->getSetupGacela();

        if (!$setup instanceof SetupGacela) {
            return null;
        }

        $supplied = $setup->getSuppliedEventDispatcher();

        if (!$supplied instanceof EventDispatcherInterface) {
            return null;
        }

        return $supplied::class;
    }

    /**
     * Whether a registered listener would run. `canCreateEventDispatcher()` is also
     * false when nothing is registered, and that is reported as enabled: only
     * `disableEventListeners()` turns them off.
     */
    private function listenersEnabled(): bool
    {
        $setup = Config::getInstance()->getSetupGacela();

        if (!$setup instanceof SetupGacela) {
            return true;
        }

        if ($this->specificListenerTotal() + $this->genericListenerCount() === 0) {
            return true;
        }

        return $setup->canCreateEventDispatcher();
    }

    private function getHelpText(): string
    {
        return <<<'HELP'
Lists every event class the framework can dispatch, whether anything listens to
it, and whether it is dispatched on the class-resolution hot path.

The events this project declares are listed too, marked `project`. They are
found under the paths module discovery walks -- `appModulePaths`, or the
application root -- by implementing GacelaEventInterface or being named
`*Event`. An event of yours that is missing is one no listener registration can
be checked against.

A specific listener matches by inheritance, so an event can be covered by a
listener that never names it -- one registered against a parent class or against
GacelaEventInterface. The listener column names the target that covers it.

<info>Examples:</info>
  # The whole catalog, the framework's events and yours
  vendor/bin/gacela debug:events

  # Only the events something listens to
  vendor/bin/gacela debug:events --listened

  # Only the class-resolution events
  vendor/bin/gacela debug:events ClassResolver

  # Only your own, if they share a namespace
  vendor/bin/gacela debug:events App\\

<comment>Complements:</comment>
  vendor/bin/gacela doctor                names a listener target no event can ever be
HELP;
    }
}
