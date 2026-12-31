<?php

declare(strict_types=1);

namespace Gacela\Console\Application\CacheWarm;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function sprintf;
use function str_repeat;

final class CacheWarmOutputFormatter
{
    public function __construct(
        private readonly OutputInterface $output,
    ) {
    }

    public function writeHeader(): void
    {
        $this->output->writeln('');
        $this->output->writeln('<info>Warming Gacela cache...</info>');
        $this->output->writeln(sprintf('<info>%s</info>', str_repeat('=', 60)));
        $this->output->writeln('');
    }

    public function writeCouldNotRemove(string $filename): void
    {
        $this->output->writeln(sprintf('<error>✗ Could not remove: %s</error>', $filename));
    }

    public function writeCouldNotWrite(string $filename): void
    {
        $this->output->writeln(sprintf('<error>✗ Could not write: %s</error>', $filename));
    }

    public function writeCacheCleared(): void
    {
        $this->output->writeln('<fg=yellow>Cleared existing cache</>');
        $this->output->writeln('');
    }

    public function writeModuleDiscoveryWarning(string $errorMessage): void
    {
        $this->output->writeln('<fg=yellow>Warning: Some modules could not be discovered due to errors</>');
        $this->output->writeln(sprintf('  Error: %s', $errorMessage));
    }

    /**
     * @param list<mixed> $modules
     */
    public function writeModulesFound(array $modules): void
    {
        $count = count($modules);
        $this->output->writeln(sprintf('<fg=cyan>Found %d module%s</>', $count, $count === 1 ? '' : 's'));
        $this->output->writeln('');
    }

    public function writeFacadeNotLoaded(string $description): void
    {
        $this->output->writeln(sprintf('<fg=red>✗ Not warmed:</> %s', $description));
        $this->output->writeln('');
    }

    public function writeModuleName(string $moduleName): void
    {
        $this->output->writeln(sprintf('<comment>Processing:</> %s', $moduleName));
    }

    public function writeClassResolved(string $type, string $className): void
    {
        $this->output->writeln(sprintf('  <fg=green>✓ Resolved %s:</> %s', $type, $className));
    }

    public function writeClassSkipped(string $type, string $className): void
    {
        $this->output->writeln(sprintf('  <fg=yellow>⚠ Skipped %s:</> %s (class not found)', $type, $className));
    }

    public function writeClassFailed(string $type, string $className, string $errorMessage): void
    {
        $this->output->writeln(sprintf('  <fg=red>✗ Failed %s:</> %s (%s)', $type, $className, $errorMessage));
    }

    public function writePillarNotBuilt(string $type, string $errorMessage): void
    {
        $this->output->writeln(sprintf('  <fg=yellow>⚠ %s could not be built here, only its class name is cached:</> %s', $type, OutputFormatter::escape($errorMessage)));
    }

    public function writeAccessorsNotCached(string $type, string $errorMessage): void
    {
        $this->output->writeln(sprintf('  <fg=yellow>⚠ Not every #[ServiceMap] accessor of the %s is cached:</> %s', $type, OutputFormatter::escape($errorMessage)));
    }

    public function writeEmptyLine(): void
    {
        $this->output->writeln('');
    }

    public function writeSummary(
        int $modulesCount,
        int $resolvedCount,
        int $skippedCount,
        int $failedCount,
        string $timeTaken,
        string $memoryUsed,
    ): void {
        $this->output->writeln(sprintf('<info>%s</info>', str_repeat('=', 60)));
        $this->output->writeln('<info>Cache warming complete!</info>');
        $this->output->writeln('');
        $this->output->writeln(sprintf('<fg=cyan>Modules processed:</> %d', $modulesCount));
        $this->output->writeln(sprintf('<fg=cyan>Classes resolved:</> %d', $resolvedCount));
        $this->output->writeln(sprintf('<fg=cyan>Classes skipped:</> %d', $skippedCount));
        $this->output->writeln(sprintf('<fg=cyan>Classes failed:</> %d', $failedCount));
        $this->output->writeln(sprintf('<fg=cyan>Time taken:</> %s', $timeTaken));
        $this->output->writeln(sprintf('<fg=cyan>Memory used:</> %s', $memoryUsed));
        $this->output->writeln('');
    }

    public function writeCacheInfo(string $cacheFile, string $cacheSize): void
    {
        $this->output->writeln(sprintf('<fg=cyan>Cache file:</> %s', $cacheFile));
        $this->output->writeln(sprintf('<fg=cyan>Cache size:</> %s', $cacheSize));
        $this->output->writeln('');
    }

    /**
     * A script that edits config and warms in one go must be able to tell
     * that the cache is not there yet.
     */
    public function writeMergedConfigCacheSkipped(): void
    {
        $this->output->writeln('<comment>Merged config cache: not written. Either a config source changed this second (the next bootstrap writes it), a value cannot be cached (a closure, or an object without __set_state()), or the cache directory is not writable.</comment>');
        $this->output->writeln('');
    }

    public function writeMergedConfigCacheInfo(string $cacheFile, string $cacheSize): void
    {
        $this->output->writeln(sprintf('<fg=cyan>Merged config cache:</> %s', $cacheFile));
        $this->output->writeln(sprintf('<fg=cyan>Merged config size:</> %s', $cacheSize));
        $this->output->writeln('');
    }

    public function writePluginMembershipSkipped(): void
    {
        $this->output->writeln('<comment>Membership cache: not written, file caching is disabled</comment>');
        $this->output->writeln('');
    }

    public function writePluginMembershipInfo(string $cacheFile, int $pluginCount, int $tagCount, int $listenerCount): void
    {
        $this->output->writeln(sprintf('<fg=cyan>Membership cache:</> %s', $cacheFile));
        $this->output->writeln(sprintf('<fg=cyan>#[Plugin] classes:</> %d', $pluginCount));
        $this->output->writeln(sprintf('<fg=cyan>#[Tag] classes:</> %d', $tagCount));
        $this->output->writeln(sprintf('<fg=cyan>#[AsListener] methods:</> %d', $listenerCount));
        $this->output->writeln('');
    }

    /**
     * @param list<string> $problems
     */
    public function writeMembershipProblems(array $problems): void
    {
        $this->output->writeln('<fg=yellow>Warning: the membership cache was not written:</>');
        foreach ($problems as $problem) {
            $this->output->writeln('  ' . $problem);
        }

        $this->output->writeln('');
    }

    public function writePluginMembershipWarning(string $cacheFile): void
    {
        $this->output->writeln(sprintf('<fg=yellow>Warning: could not write the membership cache to %s.</>', $cacheFile));
        $this->output->writeln('<comment>Plugin stacks, tags and module events will scan for their attributes on first use instead.</>');
        $this->output->writeln('');
    }

    public function writeCacheWarning(bool $cacheEnabled): void
    {
        if ($cacheEnabled) {
            $this->output->writeln('<fg=yellow>Warning: Cache file was not created.</>');
            $this->output->writeln('');

            return;
        }

        $this->output->writeln('<fg=yellow>Warning: Cache file was not created: file caching is disabled.</>');
        $this->output->writeln('<comment>Enable file caching in your gacela.php configuration:</>');
        $this->output->writeln('<comment>  $config->enableFileCache();</>');
        $this->output->writeln('');
    }
}
