<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\DtoGenerate;

use Gacela\Console\Domain\DtoGenerate\DtoClassBuilder;
use Gacela\Framework\Dto\Schema\DtoType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function escapeshellarg;
use function exec;
use function file_put_contents;
use function implode;
use function sprintf;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

use const PHP_BINARY;

final class DtoClassBuilderTest extends TestCase
{
    /**
     * Free text in a description must not end the docblock early or leave a
     * line without its ` * `: the generated file has to compile.
     */
    public function test_a_description_with_a_comment_marker_and_a_line_break_still_compiles(): void
    {
        $className = 'GacelaTest\Generated\Dto' . uniqid() . '\Schedule';

        $source = (new DtoClassBuilder())->build($className, [
            'interval' => DtoType::int()->describe("Runs every */5 minutes\nin cron syntax"),
        ]);
        eval(substr($source, strlen('<?php')));

        /** @var class-string $className */
        $doc = (string) (new ReflectionMethod($className, 'getInterval'))->getDocComment();
        self::assertStringContainsString('Runs every *\/5 minutes', $doc);
        self::assertStringContainsString("\n     * in cron syntax", $doc);
    }

    /**
     * The generated file imports two classes, and PHP refuses a class that has
     * the name of an import.
     */
    #[DataProvider('namesTheFileImports')]
    public function test_a_shape_named_like_an_import_compiles(string $shortName): void
    {
        $source = (new DtoClassBuilder())->build('App\Dto\\' . $shortName, ['id' => DtoType::int()->required()]);

        $this->assertCompiles($source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesTheFileImports(): iterable
    {
        yield 'PublicApi' => ['PublicApi'];
        yield 'publicapi' => ['publicapi'];
        yield 'MissingDtoPropertyException' => ['MissingDtoPropertyException'];
    }

    private function assertCompiles(string $code): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'gacela-lint-');
        file_put_contents($file, $code);
        exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $output, $exitCode);
        unlink($file);

        self::assertSame(0, $exitCode, implode("\n", $output));
    }
}
