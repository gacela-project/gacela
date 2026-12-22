<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Gacela\Framework\Profiler\Profiler;
use Gacela\Framework\Profiler\TProfileEntry;
use LogicException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;
use function usort;

final class ProfileReportCommand extends Command
{
    private const FORMATS = ['table', 'json', 'summary'];

    private const SORTS = ['duration', 'memory', 'operation'];

    /**
     * Unreachable: the value was checked against the list above before we got
     * here. It is a throw rather than a `default` arm doing something sensible
     * because the way this becomes reachable is adding an entry to one of those
     * lists and not wiring it up -- and then a `default` would quietly render
     * the table for a format someone just added.
     */
    private const UNWIRED = 'A value accepted by %s reached a match that does not handle it: "%s".';

    protected function configure(): void
    {
        $this->setName('profile:report')
            ->setDescription('Display performance profiling report')
            ->addOption(
                'format',
                'f',
                InputOption::VALUE_REQUIRED,
                'Output format: table, json, summary',
                'table',
            )
            ->addOption('json', 'j', InputOption::VALUE_NONE, 'Shorthand for --format=json')
            ->addOption(
                'sort',
                's',
                InputOption::VALUE_REQUIRED,
                'Sort by: duration, memory, operation',
                'duration',
            )
            ->setHelp($this->getHelpText());
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $profiler = Profiler::getInstance();
        // Read before the early returns below, both of which a `--format=json`
        // consumer reaches: those are the two runs where there is nothing to
        // report, which is exactly when a CI job is parsing the output.
        $format = ConsoleInput::format($input, 'table');
        $sortBy = ConsoleInput::option($input, 'sort');

        // Both refused before the early returns below, so a misspelling is
        // reported on a run with nothing to report too -- otherwise `--sort=meory`
        // is only ever answered when the profiler happens to have entries.
        foreach ([['format', $format, self::FORMATS], ['sort', $sortBy, self::SORTS]] as [$option, $value, $allowed]) {
            $unknown = ConsoleChoice::unknown($option, $value, $allowed);
            if ($unknown !== null) {
                $output->writeln($unknown);

                return self::FAILURE;
            }
        }

        if (!$profiler->isEnabled()) {
            if ($format === 'json') {
                $this->outputJson([], $profiler, $output);

                return self::SUCCESS;
            }

            $output->writeln('<comment>Profiler is not enabled. Enable it with Profiler::getInstance()->enable()</comment>');
            $output->writeln('');

            return self::SUCCESS;
        }

        $entries = $profiler->getEntries();
        $unfinished = $profiler->getUnfinishedOperations();

        if ($entries === []) {
            // Not merely empty: everything started and nothing stopped lands
            // here too, and then `unfinished` is the whole of the report.
            if ($format === 'json') {
                $this->outputJson([], $profiler, $output);

                return self::SUCCESS;
            }

            $output->writeln('<info>No profiling data available</info>');
            $this->writeUnfinished($unfinished, $output);
            $output->writeln('');

            return self::SUCCESS;
        }

        $entries = $this->sortEntries($entries, $sortBy);

        // `table` by name rather than as the default arm: the value is one of
        // self::FORMATS by now, so an arm that catches "anything else" would
        // only catch a format added to that list and never wired up here.
        match ($format) {
            'json' => $this->outputJson($entries, $profiler, $output),
            'summary' => $this->outputSummary($profiler, $output),
            'table' => $this->outputTable($entries, $profiler, $output),
            default => throw new LogicException(sprintf(self::UNWIRED, 'FORMATS', $format)),
        };

        // Not for `json`, whose consumer parses a document rather than reading
        // prose, and which already carries the same list in a field of its own.
        if ($format !== 'json') {
            $this->writeUnfinished($unfinished, $output);
        }

        return self::SUCCESS;
    }

    /**
     * The operations still open when the report ran.
     *
     * An operation missing from the report because its `stop()` misspelled the
     * subject looks exactly like one that was never instrumented. This is the
     * difference, and it is the reason a reader would look here at all.
     *
     * @param array<string, int> $unfinished
     */
    private function writeUnfinished(array $unfinished, OutputInterface $output): void
    {
        if ($unfinished === []) {
            return;
        }

        $output->writeln('');
        $output->writeln('<comment>Started and never stopped:</comment>');

        foreach ($unfinished as $key => $openCount) {
            $output->writeln(sprintf(
                '  %s%s',
                $key,
                $openCount > 1 ? sprintf(' (%d open)', $openCount) : '',
            ));
        }

        $output->writeln('<comment>A stop() must match its start() on both operation and subject.</comment>');
    }

    /**
     * @param list<\Gacela\Framework\Profiler\TProfileEntry> $entries
     *
     * @return list<\Gacela\Framework\Profiler\TProfileEntry>
     */
    private function sortEntries(array $entries, string $sortBy): array
    {
        usort($entries, static fn (TProfileEntry $a, TProfileEntry $b): int => match ($sortBy) {
            'memory' => $b->memoryUsage <=> $a->memoryUsage,
            'operation' => $a->operation <=> $b->operation,
            'duration' => $b->duration <=> $a->duration,
            default => throw new LogicException(sprintf(self::UNWIRED, 'SORTS', $sortBy)),
        });

        return $entries;
    }

    /**
     * @param list<\Gacela\Framework\Profiler\TProfileEntry> $entries
     */
    private function outputTable(array $entries, Profiler $profiler, OutputInterface $output): void
    {
        ConsoleSection::title($output, 'Performance Profiling Report');

        $table = new Table($output);
        $table->setStyle('box');
        $table->setHeaders(['Operation', 'Subject', 'Duration (ms)', 'Memory (KB)']);

        foreach ($entries as $entry) {
            $table->addRow([
                $entry->operation,
                $entry->subject,
                sprintf('%.3f', $entry->duration * 1000.0),
                sprintf('%.2f', $entry->memoryUsage / 1024),
            ]);
        }

        $table->render();
        $output->writeln('');

        $this->outputSummary($profiler, $output);
    }

    /**
     * @param list<\Gacela\Framework\Profiler\TProfileEntry> $entries
     */
    private function outputJson(array $entries, Profiler $profiler, OutputInterface $output): void
    {
        $data = [
            'entries' => [],
            'stats' => $profiler->getStats(),
            // A field of its own rather than prose: the same answer the text
            // report gives, for a consumer that parses rather than reads.
            'unfinished' => $profiler->getUnfinishedOperations(),
        ];

        foreach ($entries as $entry) {
            $data['entries'][] = [
                'operation' => $entry->operation,
                'subject' => $entry->subject,
                'start_time' => $entry->startTime,
                'end_time' => $entry->endTime,
                'duration' => $entry->duration,
                'memory_usage' => $entry->memoryUsage,
            ];
        }

        $output->writeln(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $output->writeln('');
    }

    private function outputSummary(Profiler $profiler, OutputInterface $output): void
    {
        $stats = $profiler->getStats();

        $output->writeln('<comment>Summary Statistics</comment>');
        $output->writeln(sprintf('Total Operations: <info>%d</info>', $stats['total_operations']));
        $output->writeln(sprintf('Total Duration: <info>%.3f ms</info>', $stats['total_duration'] * 1000.0));
        $output->writeln(sprintf('Average Duration: <info>%.3f ms</info>', $stats['avg_duration'] * 1000.0));
        $output->writeln(sprintf('Peak Memory: <info>%.2f KB</info>', $stats['peak_memory'] / 1024));
        $output->writeln('');

        if ($stats['by_operation'] !== []) {
            $output->writeln('<comment>By Operation:</comment>');
            $table = new Table($output);
            $table->setStyle('compact');
            $table->setHeaders(['Operation', 'Count', 'Total (ms)', 'Avg (ms)']);

            foreach ($stats['by_operation'] as $operation => $opStats) {
                $table->addRow([
                    $operation,
                    $opStats['count'],
                    sprintf('%.3f', $opStats['total_duration'] * 1000.0),
                    sprintf('%.3f', $opStats['avg_duration'] * 1000.0),
                ]);
            }

            $table->render();
            $output->writeln('');
        }
    }

    private function getHelpText(): string
    {
        return <<<'HELP'
Display performance profiling information for Gacela operations.

<info>Usage:</info>

1. Enable profiling in your bootstrap:
```php
use Gacela\Framework\Profiler\Profiler;

Profiler::getInstance()->enable();
```

2. Manually instrument the code you want to measure by wrapping it in
matching start()/stop() calls (same operation and subject):
```php
$profiler = Profiler::getInstance();

$profiler->start('db-query', 'users');
$users = $repository->findAll();
$profiler->stop('db-query', 'users');
```

3. View the profiling report:
```bash
vendor/bin/gacela profile:report
```

<info>Options:</info>
  <comment>--format</comment>  Output format
    - table: Human-readable table (default)
    - json: JSON format for programmatic processing
    - summary: Summary statistics only

  <comment>--sort</comment>  Sort entries by
    - duration: Slowest operations first (default)
    - memory: Highest memory usage first
    - operation: Alphabetically by operation type

<info>Examples:</info>
  # View detailed table
  vendor/bin/gacela profile:report

  # View only summary
  vendor/bin/gacela profile:report --format=summary

  # Sort by memory usage
  vendor/bin/gacela profile:report --sort=memory

  # Export as JSON
  vendor/bin/gacela profile:report --format=json > profile.json
HELP;
    }
}
