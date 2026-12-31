<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ServiceMapMigration;

use Gacela\Console\Domain\ClassLoading\ScannedFile;
use Gacela\Console\Domain\FileContent\FileContentIoInterface;
use OuterIterator;
use SplFileInfo;

use function file_get_contents;
use function str_contains;

/**
 * Runs {@see ServiceMapMigrator} over the paths module discovery walks. The
 * caller writes the results, or only shows them.
 */
final class ServiceMapMigrationRunner
{
    /**
     * @param OuterIterator<array-key, SplFileInfo> $fileIterator
     */
    public function __construct(
        private readonly OuterIterator $fileIterator,
        private readonly ServiceMapMigrator $migrator,
        private readonly FileContentIoInterface $fileContentIo,
    ) {
    }

    /**
     * @return list<MigrationResult> only the files that would change
     */
    public function run(string $filter, bool $dryRun): array
    {
        $changed = [];

        /** @var SplFileInfo $fileInfo */
        foreach ($this->fileIterator as $fileInfo) {
            $path = ScannedFile::pathOf($fileInfo);
            if ($path === null) {
                continue;
            }

            if ($filter !== '' && !str_contains($path, $filter)) {
                continue;
            }

            $code = file_get_contents($path);
            if ($code === false) {
                continue;
            }

            $result = $this->migrator->migrate($path, $code);
            if (!$result->hasChanges()) {
                continue;
            }

            if (!$dryRun) {
                $this->fileContentIo->filePutContents($path, $result->migratedCode);
            }

            $changed[] = $result;
        }

        return $changed;
    }
}
