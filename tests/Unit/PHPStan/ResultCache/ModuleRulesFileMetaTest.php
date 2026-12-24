<?php

declare(strict_types=1);

namespace GacelaTest\Unit\PHPStan\ResultCache;

use Gacela\PHPStan\ResultCache\ModuleRulesFileMeta;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_put_contents;
use function is_file;
use function random_bytes;
use function sys_get_temp_dir;
use function unlink;

#[RequiresMethod(ResultCacheMetaExtension::class, 'getKey')]
final class ModuleRulesFileMetaTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-module-rules-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function test_every_edit_of_the_rules_changes_the_hash(): void
    {
        $meta = new ModuleRulesFileMeta($this->file);
        $withoutFile = $meta->getHash();

        file_put_contents($this->file, '[]');
        $first = $meta->getHash();
        file_put_contents($this->file, '[ ]');

        self::assertNotSame($withoutFile, $first);
        self::assertNotSame($first, $meta->getHash());
        self::assertSame($meta->getHash(), (new ModuleRulesFileMeta($this->file))->getHash());
    }

    public function test_two_files_are_told_apart(): void
    {
        self::assertNotSame((new ModuleRulesFileMeta('a.json'))->getKey(), (new ModuleRulesFileMeta('b.json'))->getKey());
    }

    public function test_the_usual_name_is_watched_without_a_setting(): void
    {
        self::assertSame((new ModuleRulesFileMeta('module-rules.json'))->getKey(), (new ModuleRulesFileMeta())->getKey());
    }

    /**
     * PHPStan stops when two watchers have the same key.
     */
    public function test_the_one_of_the_setting_can_stand_beside_one_by_hand(): void
    {
        self::assertNotSame(
            (new ModuleRulesFileMeta('module-rules.json'))->getKey(),
            (new ModuleRulesFileMeta('module-rules.json', 'gacela-modules-setting'))->getKey(),
        );
    }
}
