<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\ServiceResolver;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Cache\FileCache;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;
use Gacela\Framework\ClassResolver\Cache\CustomServicesPhpCache;
use Gacela\Framework\Gacela;
use Gacela\Framework\Testing\ContainerFixture;
use GacelaTest\Integration\Framework\ServiceResolver\ChangedAccessor\CurrentMailer;
use GacelaTest\Integration\Framework\ServiceResolver\ChangedAccessor\DocumentsTheMailer;
use GacelaTest\Integration\Framework\ServiceResolver\ChangedAccessor\MapsTheMailer;
use GacelaTest\Integration\Framework\ServiceResolver\ChangedAccessor\PreviousMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

use function getenv;
use function putenv;

/**
 * The file cache outlives a deploy that does not clear it.
 */
final class ChangedAccessorTest extends TestCase
{
    use ContainerFixture;

    private string|false $previousCacheDir = false;

    private string $cacheFile = '';

    protected function setUp(): void
    {
        $this->previousCacheDir = getenv('GACELA_CACHE_DIR');
        $cacheDir = $this->containerTempDir();
        putenv('GACELA_CACHE_DIR=' . $cacheDir);
        $this->cacheFile = AbstractPhpFileCache::absoluteFilename($cacheDir, CustomServicesPhpCache::FILENAME, __DIR__);
    }

    protected function tearDown(): void
    {
        putenv($this->previousCacheDir === false ? 'GACELA_CACHE_DIR' : 'GACELA_CACHE_DIR=' . $this->previousCacheDir);
        $this->resetContainer();
        $this->cleanupContainerTempDirs();
    }

    #[DataProvider('staleAnswers')]
    public function test_the_attribute_wins_over_what_an_earlier_deploy_cached(string $cached): void
    {
        $this->bootstrapWithCachedAnswer(MapsTheMailer::class, $cached);

        self::assertInstanceOf(CurrentMailer::class, (new MapsTheMailer())->getMailer());
        self::assertSame(CurrentMailer::class, $this->cachedAnswerFor(MapsTheMailer::class));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function staleAnswers(): iterable
    {
        yield 'a class that still exists' => [PreviousMailer::class];
        yield 'a class that was deleted' => ['App\Deleted\Mailer'];
    }

    #[IgnoreDeprecations]
    public function test_a_docblock_is_read_again_when_the_cached_class_is_gone(): void
    {
        $this->bootstrapWithCachedAnswer(DocumentsTheMailer::class, 'App\Deleted\Mailer');

        self::assertInstanceOf(CurrentMailer::class, (new DocumentsTheMailer())->getMailer());
    }

    private function bootstrapWithCachedAnswer(string $caller, string $className): void
    {
        FileCache::writeAtomically($this->cacheFile, [$caller . '::getMailer' => $className]);

        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache()->enableFileCache();
        });
    }

    private function cachedAnswerFor(string $caller): ?string
    {
        return FileCache::readArray($this->cacheFile)[$caller . '::getMailer'] ?? null;
    }
}
