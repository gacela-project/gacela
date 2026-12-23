<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\IdeMeta;

use Gacela\Console\ConsoleFacade;
use Gacela\Console\Domain\IdeMeta\IdeMetadataPath;
use Gacela\Console\Infrastructure\Command\DoctorCommand;
use Gacela\Console\Infrastructure\Command\IdeMetaCommand;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Console\IdeMeta\Billing\BillingProvider;
use GacelaTest\Feature\Console\IdeMeta\Billing\InvoiceSender;
use GacelaTest\Feature\Console\IdeMeta\Report\ReportProvider;
use GacelaTest\Feature\Console\IdeMeta\Report\ReportRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function file_get_contents;
use function is_dir;
use function is_file;
use function rmdir;
use function unlink;

final class IdeMetaCommandTest extends TestCase
{
    protected function setUp(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
        });
    }

    protected function tearDown(): void
    {
        $file = IdeMetadataPath::fileIn(__DIR__);
        if (is_file($file)) {
            unlink($file);
        }

        $directory = IdeMetadataPath::directoryIn(__DIR__);
        if (is_file($directory)) {
            unlink($directory);
        } elseif (is_dir($directory)) {
            rmdir($directory);
        }
    }

    #[DataProvider('blockedModes')]
    public function test_a_single_file_meta_is_reported_without_being_overwritten(bool $dryRun): void
    {
        $file = IdeMetadataPath::directoryIn(__DIR__);
        $content = "<?php\nnamespace PHPSTORM_META;\n";
        file_put_contents($file, $content);
        set_error_handler(static function (int $errno, string $message): never {
            throw new RuntimeException($message);
        });

        try {
            $tester = $this->ideMeta(['--dry-run' => $dryRun]);
        } finally {
            restore_error_handler();
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('.phpstorm.meta.php is a file; move it into the .phpstorm.meta.php/ directory, PhpStorm reads every file there', trim($tester->getDisplay()));
        self::assertSame($content, file_get_contents($file));
        self::assertFileDoesNotExist(IdeMetadataPath::fileIn(__DIR__));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function blockedModes(): iterable
    {
        yield 'write' => [false];
        yield 'dry run' => [true];
    }

    public function test_it_writes_a_map_typing_each_string_id_by_its_provider_method(): void
    {
        $tester = $this->ideMeta();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        $written = file_get_contents(IdeMetadataPath::fileIn(__DIR__));

        self::assertStringContainsString(
            "'" . BillingProvider::INVOICE_SENDER . "' => \\" . InvoiceSender::class . '::class,',
            (string) $written,
        );
        self::assertStringContainsString(
            "'" . ReportProvider::REPORT_RENDERER . "' => \\" . ReportRenderer::class . '::class,',
            (string) $written,
        );
    }

    public function test_the_wildcard_covers_every_id_that_names_a_class(): void
    {
        $this->ideMeta();

        self::assertStringContainsString("'' => '@',", (string)file_get_contents(IdeMetadataPath::fileIn(__DIR__)));
    }

    /**
     * The map is keyed by argument value across the whole application, while
     * `getProvidedDependency()` reads the calling module's own container. An id
     * two modules type differently therefore has no single right answer, and a
     * wrong one would type-check a call that fails.
     */
    public function test_an_id_two_modules_type_differently_is_reported_and_left_out(): void
    {
        $tester = $this->ideMeta();

        self::assertStringContainsString(BillingProvider::SHARED_ID, $tester->getDisplay());
        self::assertStringContainsString(InvoiceSender::class, $tester->getDisplay());
        self::assertStringContainsString(ReportRenderer::class, $tester->getDisplay());

        self::assertStringNotContainsString(
            "'" . BillingProvider::SHARED_ID . "' =>",
            (string)file_get_contents(IdeMetadataPath::fileIn(__DIR__)),
        );
    }

    /**
     * A map value is a class name, so an `array` return has nothing truthful to
     * put there.
     */
    public function test_an_id_whose_provider_returns_no_class_is_left_out(): void
    {
        $this->ideMeta();

        self::assertStringNotContainsString("'COMMANDS'", (string)file_get_contents(IdeMetadataPath::fileIn(__DIR__)));
    }

    public function test_a_dry_run_reports_the_change_and_writes_nothing(): void
    {
        $tester = $this->ideMeta(['--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('would change', $tester->getDisplay());
        self::assertFileDoesNotExist(IdeMetadataPath::fileIn(__DIR__));
    }

    /**
     * Rewriting identical bytes would move the modification time of a file an
     * editor watches, and would make the doctor check unable to tell a real
     * change from a regeneration.
     */
    public function test_regenerating_an_unchanged_application_reports_up_to_date(): void
    {
        $this->ideMeta();
        $tester = $this->ideMeta();

        self::assertStringContainsString('is up to date', $tester->getDisplay());
    }

    public function test_a_dry_run_over_an_up_to_date_file_reports_it_up_to_date(): void
    {
        $this->ideMeta();
        $tester = $this->ideMeta(['--dry-run' => true]);

        self::assertStringContainsString('is up to date', $tester->getDisplay());
        self::assertFileExists(IdeMetadataPath::fileIn(__DIR__));
    }

    /**
     * @param array<string, bool> $input
     */
    #[DataProvider('doctorFilters')]
    public function test_doctor_compares_the_file_with_the_whole_application(string $filter): void
    {
        $this->ideMeta();

        $doctor = new CommandTester(new DoctorCommand());
        $doctor->execute(['filter' => $filter]);
        self::assertStringContainsString("    matches the #[Provides] attributes\n", $doctor->getDisplay(true));

        file_put_contents(IdeMetadataPath::fileIn(__DIR__), '<?php');
        $doctor->execute(['filter' => $filter]);
        self::assertStringContainsString('no longer matches the #[Provides] attributes', $doctor->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function doctorFilters(): iterable
    {
        yield 'every module' => [''];
        yield 'one module' => ['Billing'];
    }

    public function test_the_modules_the_caller_already_found_are_not_looked_for_again(): void
    {
        $facade = new ConsoleFacade();

        self::assertGreaterThan(0, $facade->generateIdeMetadata(dryRun: true)->typedIds);
        self::assertSame(0, $facade->generateIdeMetadata(dryRun: true, modules: [])->typedIds);
    }

    private function ideMeta(array $input = []): CommandTester
    {
        $tester = new CommandTester(new IdeMetaCommand());
        $tester->execute($input);

        return $tester;
    }
}
