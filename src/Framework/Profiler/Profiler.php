<?php

declare(strict_types=1);

namespace Gacela\Framework\Profiler;

use function count;
use function hrtime;
use function memory_get_usage;
use function round;

/**
 * @psalm-type OperationStats = array{count: int, total_duration: float, avg_duration: float}
 */
final class Profiler
{
    private static ?self $instance = null;

    private bool $enabled = false;

    /** @var list<TProfileEntry> */
    private array $entries = [];

    /**
     * A stack of start times per `operation:subject`, because nested or recursive
     * calls carry the same label.
     *
     * @var array<non-empty-string, non-empty-list<float>>
     */
    private array $activeOperations = [];

    private function __construct()
    {
    }

    public static function getInstance(): self
    {
        if (!self::$instance instanceof self) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function disable(): void
    {
        $this->enabled = false;

        // stop() does nothing while disabled, so an open span would be closed
        // after a later enable() and include the time in between.
        $this->activeOperations = [];
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @param non-empty-string $operation
     * @param non-empty-string $subject
     */
    public function start(string $operation, string $subject): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->activeOperations[$this->keyFor($operation, $subject)][] = $this->getCurrentTime();
    }

    /**
     * @param non-empty-string $operation
     * @param non-empty-string $subject
     */
    public function stop(string $operation, string $subject): void
    {
        if (!$this->enabled) {
            return;
        }

        $endTime = $this->getCurrentTime();
        $key = $this->keyFor($operation, $subject);

        if (!isset($this->activeOperations[$key])) {
            // A stop() with no matching start() is ignored rather than
            // recorded: there is no start time to measure from.
            return;
        }

        $startTime = $this->popStartTime($key);

        $this->entries[] = new TProfileEntry(
            operation: $operation,
            subject: $subject,
            startTime: $startTime,
            endTime: $endTime,
            duration: $endTime - $startTime,
            memoryUsage: memory_get_usage(true),
        );
    }

    /**
     * Operations started and never stopped, with how many of each are still open,
     * keyed `operation:subject`. A stop() that does not match its start() is
     * ignored, so this is where a typo in either shows up.
     *
     * @return array<string, int>
     */
    public function getUnfinishedOperations(): array
    {
        $unfinished = [];

        // No emptiness check: popStartTime() unsets the key when its last span
        // closes, so a key that is here has spans still open.
        foreach ($this->activeOperations as $key => $startTimes) {
            $unfinished[$key] = count($startTimes);
        }

        return $unfinished;
    }

    /**
     * @return list<TProfileEntry>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * @return array{
     *     total_operations: int,
     *     total_duration: float,
     *     avg_duration: float,
     *     peak_memory: int,
     *     by_operation: array<string, OperationStats>
     * }
     */
    public function getStats(): array
    {
        $totalDuration = 0.0;
        $peakMemory = 0;

        /** @var array<string, array{count: int, total_duration: float}> $tally */
        $tally = [];
        foreach ($this->entries as $entry) {
            $totalDuration += $entry->duration;
            $peakMemory = max($peakMemory, $entry->memoryUsage);

            if (!isset($tally[$entry->operation])) {
                $tally[$entry->operation] = ['count' => 0, 'total_duration' => 0.0];
            }

            ++$tally[$entry->operation]['count'];
            $tally[$entry->operation]['total_duration'] += $entry->duration;
        }

        /** @var array<string, OperationStats> $byOperation */
        $byOperation = [];
        foreach ($tally as $operation => $stats) {
            $byOperation[$operation] = [
                'count' => $stats['count'],
                // Averaged from the unrounded sum, so rounding does not compound.
                'total_duration' => round($stats['total_duration'], 6),
                'avg_duration' => $this->average($stats['total_duration'], $stats['count']),
            ];
        }

        $totalOperations = count($this->entries);

        return [
            'total_operations' => $totalOperations,
            'total_duration' => round($totalDuration, 6),
            'avg_duration' => $this->average($totalDuration, $totalOperations),
            'peak_memory' => $peakMemory,
            'by_operation' => $byOperation,
        ];
    }

    public function reset(): void
    {
        $this->entries = [];
        $this->activeOperations = [];
    }

    /**
     * Takes the innermost start time off the stack. The key is dropped once its
     * stack is empty, so `isset()` says whether anything is still open.
     *
     * @param non-empty-string $key
     */
    private function popStartTime(string $key): float
    {
        $stack = $this->activeOperations[$key];
        $startTime = array_pop($stack);

        if ($stack === []) {
            unset($this->activeOperations[$key]);
        } else {
            $this->activeOperations[$key] = $stack;
        }

        return $startTime;
    }

    /**
     * @param non-empty-string $operation
     * @param non-empty-string $subject
     *
     * @return non-empty-string
     */
    private function keyFor(string $operation, string $subject): string
    {
        return $operation . ':' . $subject;
    }

    /**
     * @infection-ignore-all
     */
    private function average(float $sum, int $count): float
    {
        if ($count === 0) {
            return 0.0;
        }

        return round($sum / (float)$count, 6);
    }

    private function getCurrentTime(): float
    {
        return (float)hrtime(true) / 1e9;
    }
}
