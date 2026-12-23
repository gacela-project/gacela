<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\Doctor;

use ArrayObject;
use Gacela\Console\Infrastructure\Command\DebugGraphCommand;
use Gacela\Console\Infrastructure\Command\DebugModulesCommand;
use Gacela\Console\Infrastructure\Command\DoctorCommand;
use Gacela\Console\Infrastructure\Command\ListModulesCommand;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\ClassResolver\Cache\AbstractPhpFileCache;
use Gacela\Framework\ClassResolver\Cache\ClassNamePhpCache;
use Gacela\Framework\ClassResolver\ClassResolverCache;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Event\GacelaEventInterface;
use Gacela\Framework\Gacela;
use Gacela\Framework\Health\HealthStatus;
use Gacela\Framework\Health\ModuleHealthCheckInterface;
use Gacela\Framework\Plugins\Membership\MembershipCache;
use GacelaTest\Feature\Console\Doctor\Fixtures\AbstractHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\DegradedWithMetadataHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\DegradedWithoutMetadataHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\FakeHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\NeedsPdoHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\ThrowingNameHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\UnhealthyHealthCheck;
use GacelaTest\Feature\Console\Doctor\Fixtures\UnhealthyWithMetadataHealthCheck;
use GacelaTest\Feature\Framework\PluginAttribute\Checkout\Discount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_filter;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function implode;
use function is_dir;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;

use function unlink;

use const JSON_THROW_ON_ERROR;

final class DoctorCommandTest extends TestCase
{
    private string $cacheDir = '';

    protected function setUp(): void
    {
        // The default cache directory is `sys_get_temp_dir()`, which is shared
        // with every other Gacela app on the machine -- CacheStalenessCheck then
        // reports on someone else's entries and the exit code stops being a
        // function of this test. Point the cache somewhere this test owns.
        $this->cacheDir = sys_get_temp_dir() . '/gacela-doctor-' . bin2hex(random_bytes(4));
        mkdir($this->cacheDir, 0777, true);
        putenv('GACELA_CACHE_DIR=' . $this->cacheDir);
    }

    protected function tearDown(): void
    {
        putenv('GACELA_CACHE_DIR');

        // The dir is this test's own random-named temp dir, so sweeping it by
        // glob names exactly what the test created -- and needs no bootstrap,
        // which tearDown cannot assume survived the test.
        foreach (glob($this->cacheDir . '/gacela-*.php') ?: [] as $cacheFile) {
            unlink($cacheFile);
        }

        if (is_dir($this->cacheDir)) {
            rmdir($this->cacheDir);
        }
    }

    public function test_a_root_without_gacela_php_is_named_as_running_on_defaults(): void
    {
        Gacela::bootstrap($this->cacheDir, static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
        });

        $tester = new CommandTester(new DoctorCommand());
        $tester->execute([]);

        self::assertStringContainsString('gacela.php: not found at ' . $this->cacheDir, $tester->getDisplay());
        self::assertStringContainsString('running on defaults', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function test_missing_gacela_php_is_informational_with_only_problems_and_strict(): void
    {
        $tester = $this->doctor([], ['--only-problems' => true, '--strict' => true]);

        self::assertStringContainsString('gacela.php: not found at ' . __DIR__, $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function test_a_root_with_gacela_php_has_no_defaults_notice(): void
    {
        $configFile = $this->cacheDir . DIRECTORY_SEPARATOR . 'gacela.php';
        file_put_contents($configFile, '<?php return static function (): void {};');

        try {
            Gacela::bootstrap($this->cacheDir, static function (GacelaConfig $config): void {
                $config->resetInMemoryCache();
            });

            $tester = new CommandTester(new DoctorCommand());
            $tester->execute([]);

            self::assertStringNotContainsString('gacela.php: not found', $tester->getDisplay());
            self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        } finally {
            unlink($configFile);
        }
    }

    /**
     * `doctor` runs more checks than any other command and is the only one
     * whose exit code depends on a distinction the flags do not explain: an
     * error always fails, a warning fails only under `--strict`.
     *
     * The help is asserted for that model rather than for a list of checks --
     * a run already names every check it made, and a list here would go stale
     * the next time one is added.
     */
    public function test_the_help_explains_the_verdict_model(): void
    {
        $help = (new DoctorCommand())->getHelp();

        self::assertStringContainsString('always fail the run', $help);
        self::assertStringContainsString('--strict', $help);
        self::assertStringContainsString('narrows which modules get inspected, not which checks run', $help);
    }

    /**
     * The claim above about the filter, checked against the command rather than
     * trusted: every check reports either way, and only the modules they walk
     * change.
     */
    public function test_a_filter_matching_nothing_still_reports_every_check(): void
    {
        $unfiltered = $this->statusLinesOf($this->doctor([]));
        $filtered = $this->statusLinesOf($this->doctor([], ['filter' => 'NoSuchNamespaceXYZ']));

        // Two empty lists are also "the same", and would prove nothing.
        self::assertGreaterThan(10, count($unfiltered));
        self::assertSame($unfiltered, $filtered);
    }

    /**
     * Every check works from the modules discovery returned, so a narrowed scan
     * narrows all of them at once -- silently. `appModulePaths` is what narrows
     * it, and this repository's own gacela.php pins it to `src`, which is how a
     * run over a project with a hundred modules can inspect one and look fine.
     *
     * The report names the paths it walked, so the scope of every verdict below
     * it is on the screen rather than in a config file the reader has to think
     * of opening.
     */
    public function test_the_report_names_the_paths_discovery_walked(): void
    {
        $display = $this->doctor([])->getDisplay();

        self::assertStringContainsString('Scanned: ', $display);
    }

    /**
     * The scope line is only worth having if it is true. An `appModulePaths`
     * entry that is not a directory is skipped by discovery, so every check
     * below runs without it -- and dropping it from the report silently is the
     * same failure as listing it as scanned, one report further along.
     */
    public function test_a_configured_path_that_scans_nothing_is_reported_not_dropped(): void
    {
        $root = sys_get_temp_dir() . '/gacela-doctor-badpath-' . bin2hex(random_bytes(4));
        mkdir($root . '/real', 0777, true);

        $notices = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$notices): bool {
            $notices[] = $errstr;

            return true;
        });

        try {
            Gacela::bootstrap($root, static function (GacelaConfig $config): void {
                $config->resetInMemoryCache();
                $config->setAppModulePaths(['real', 'not-there']);
            });

            $tester = new CommandTester(new DoctorCommand());
            $tester->execute([]);
            $display = $tester->getDisplay();

            self::assertStringContainsString('Scanned: real', $display);
            self::assertStringNotContainsString('Scanned: real, not-there', $display);
            self::assertStringContainsString('not-there', $display);

            // Reported as a check too, not only as a header line: a header is
            // read once, and `--strict` is what a CI job can fail on.
            self::assertStringContainsString('module paths', $display);
            self::assertStringNotContainsString('✓ All checks passed', $display);
        } finally {
            restore_error_handler();
            // Names exactly what this test created.
            rmdir($root . '/real');
            rmdir($root);
        }

        self::assertSame([], $notices);
    }

    /**
     * @param class-string<Command> $commandClass
     * @param array<string, bool|string> $input
     */
    #[DataProvider('moduleDiscoveryJsonCommands')]
    public function test_a_configured_path_that_scans_nothing_does_not_break_the_json_document(string $commandClass, array $input): void
    {
        $notices = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$notices): bool {
            $notices[] = $errstr;

            return true;
        });

        try {
            Gacela::bootstrap(__DIR__ . '/../ListModules', static function (GacelaConfig $config): void {
                $config->resetInMemoryCache();
                $config->setFileCache(false);
                $config->setAppModulePaths(['TestModule1', 'not-there']);
            });
            $tester = new CommandTester(new $commandClass());
            $tester->execute($input);
            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);

            if ($commandClass === DoctorCommand::class) {
                self::assertSame(['not-there'], $decoded['unscanned']);
                self::assertIsArray($decoded['checks']);
                $checks = array_column($decoded['checks'], 'status', 'name');
                self::assertSame('warn', $checks['module paths']);
            }

            self::assertSame([], $notices, 'PHP warnings would corrupt the JSON document');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return iterable<string, array{class-string<Command>, array<string, bool|string>}>
     */
    public static function moduleDiscoveryJsonCommands(): iterable
    {
        yield 'doctor' => [DoctorCommand::class, ['--format' => 'json']];
        yield 'list modules' => [ListModulesCommand::class, ['--json' => true]];
        yield 'debug modules' => [DebugModulesCommand::class, ['--json' => true]];
        yield 'debug graph' => [DebugGraphCommand::class, ['--format' => 'json']];
    }

    public function test_the_json_report_carries_the_scanned_paths_too(): void
    {
        $tester = $this->doctor([], ['--format' => 'json']);

        /** @var array{scanned: list<string>, checks: list<array<string, mixed>>} $decoded */
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('scanned', $decoded);
        self::assertNotEmpty($decoded['scanned']);
        // Still a document about checks; the scope is added, not substituted.
        self::assertArrayHasKey('checks', $decoded);
    }

    /**
     * The filter narrows which modules get inspected, not which checks run, so
     * a filter matching nothing leaves every module-scoped check reporting "no
     * modules discovered" and the run ending in `All checks passed`. A typo in
     * `doctor App/Blog` therefore reads as a clean bill of health.
     *
     * `Scanned:` cannot answer this one: the paths really were walked, and the
     * filter excluded what they found afterwards.
     */
    public function test_a_filter_that_matched_no_module_says_so(): void
    {
        $display = $this->doctor([], ['filter' => 'NoSuchNamespaceXYZ'])->getDisplay();

        self::assertStringContainsString('NoSuchNamespaceXYZ', $display);
        self::assertStringContainsString('matched no modules', $display);
    }

    /**
     * The positive branch needs a root that actually has modules, and this
     * test's own directory has none -- which is why the filter cases here all
     * report zero. `ListModules` carries three fixture modules.
     */
    public function test_a_filter_that_matched_modules_is_reported_without_the_warning(): void
    {
        Gacela::bootstrap(__DIR__ . '/../ListModules', static function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
        });

        $tester = new CommandTester(new DoctorCommand());
        $tester->execute(['filter' => 'TestModule1']);

        $display = $tester->getDisplay();

        self::assertStringContainsString('Filter: TestModule1', $display);
        self::assertStringContainsString('1 module(s)', $display);
        self::assertStringNotContainsString('matched no modules', $display);
    }

    public function test_no_filter_says_nothing_about_one(): void
    {
        self::assertStringNotContainsString('Filter:', $this->doctor([])->getDisplay());
    }

    public function test_the_json_report_carries_the_filter_and_the_module_count(): void
    {
        $tester = $this->doctor([], ['filter' => 'NoSuchNamespaceXYZ', '--format' => 'json']);

        /** @var array{filter: string, modules: int} $decoded */
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('NoSuchNamespaceXYZ', $decoded['filter']);
        self::assertSame(0, $decoded['modules']);
    }

    /**
     * `--format=xml` used to print the text report and exit 0, so a pipeline
     * that asked for a document it cannot produce could not tell that run apart
     * from a healthy one.
     */
    public function test_an_unknown_format_is_refused_rather_than_answered_with_text(): void
    {
        $tester = $this->doctor([], ['--format' => 'xml']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Unknown format "xml". Use one of: text, json', $tester->getDisplay());
        self::assertStringNotContainsString('Gacela Doctor', $tester->getDisplay());
    }

    public function test_reports_every_built_in_check_when_nothing_is_registered(): void
    {
        $tester = $this->doctor([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([
            '✓ cache staleness',
            '✓ cache directory',
            // Ahead of every module-scoped check, because it is about the
            // input all of them share.
            '✓ module paths',
            '✓ suffix configuration',
            '✓ class filenames',
            '✓ undiscovered facades',
            '✓ unresolved pillar files',
            '✓ cacheable storage',
            '✓ bindings',
            '✓ plugin stacks',
            '✓ plugin, tag and listener attributes',
            '✓ handler registries',
            '✓ duplicate provided ids',
            '✓ unusable #[Provides]',
            '✓ config sources',
            '✓ config environment layers',
            '✓ config schema',
            '✓ published stubs',
            '✓ event listeners',
            '✓ service extensions',
            '✓ tagged services',
            '✓ package manifests',
            // Beside the manifest check, because both read
            // `vendor/composer/installed.json` -- one about what a package
            // imports, this one about what it declares to Gacela.
            '✓ discovered packages',
            '✓ IDE metadata',
            '✓ All checks passed',
        ], $this->statusLinesOf($tester));
    }

    /**
     * An extension on an id no Provider ever set()s is accepted and applied
     * nowhere (#683); doctor is the surface that says so.
     */
    public function test_an_extension_on_an_id_nobody_registers_warns_naming_the_id(): void
    {
        $cacheDir = $this->cacheDir;

        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($cacheDir): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false, $cacheDir);
            $config->extendService('ARRAY_AS_OBJETC', static function (): void {
            });
        });

        $tester = new CommandTester(new DoctorCommand());
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), 'a warning must not fail a non-strict run');
        self::assertContains('⚠ service extensions', $this->statusLinesOf($tester));
        self::assertStringContainsString('ARRAY_AS_OBJETC', $tester->getDisplay());
    }

    public function test_an_unmatched_extension_fails_a_strict_run(): void
    {
        $cacheDir = $this->cacheDir;

        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($cacheDir): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false, $cacheDir);
            $config->extendService('ARRAY_AS_OBJETC', static function (): void {
            });
        });

        $tester = new CommandTester(new DoctorCommand());
        $tester->execute(['--strict' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /**
     * A full run is a lot of "✓" to read to find the one "⚠". `-q` is not the
     * answer: it suppresses everything, so `--strict -q` fails a build with no
     * indication of what failed.
     *
     * The count is deliberately not written out here. The changelog's copy of
     * this sentence is guarded by
     * `test_the_changelog_counts_the_checks_doctor_actually_runs()`; an
     * unguarded second copy would just be one more number to get wrong -- as
     * this one was, sitting at "Twelve" through six more checks.
     */
    public function test_only_problems_hides_the_passing_checks(): void
    {
        $tester = $this->doctor([UnhealthyHealthCheck::class], ['--only-problems' => true]);

        $lines = $this->statusLinesOf($tester);

        self::assertContains('✗ module health: UnhealthyModule', $lines);
        self::assertNotContains('✓ cache staleness', $lines);
        self::assertNotContains('✓ event listeners', $lines);
    }

    /**
     * The remediation is the reason to read the line at all, so hiding the
     * passing checks must not hide it.
     */
    public function test_only_problems_keeps_the_detail_of_what_it_reports(): void
    {
        $tester = $this->doctor([DegradedWithMetadataHealthCheck::class], ['--only-problems' => true]);

        $display = $tester->getDisplay();

        self::assertStringContainsString('Cache is stale', $display);
        self::assertStringContainsString('stale-entries: 42', $display);
    }

    /**
     * A clean run still says so. Printing nothing would leave "did it even
     * run?" open -- which is what `-q` already does.
     */
    public function test_only_problems_still_reports_a_clean_run(): void
    {
        $tester = $this->doctor([], ['--only-problems' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertContains('✓ All checks passed', $this->statusLinesOf($tester));
    }

    public function test_only_problems_does_not_change_the_exit_code(): void
    {
        $strict = $this->doctor([DegradedWithoutMetadataHealthCheck::class], ['--only-problems' => true, '--strict' => true]);

        self::assertSame(Command::FAILURE, $strict->getStatusCode(), 'a warning still fails --strict');
    }

    public function test_a_registered_health_check_is_appended_to_the_built_in_ones(): void
    {
        $tester = $this->doctor([FakeHealthCheck::class]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        // The registered check runs after the built-in ones, and its detail is
        // shown. Located from the end rather than by index: which position that
        // is changes whenever a built-in check is added, and the claim here is
        // about the order, not the count.
        $lines = $this->statusLinesOf($tester);

        self::assertSame('✓ All checks passed', array_pop($lines));
        self::assertSame('✓ module health: FakeModule', array_pop($lines));
        self::assertStringContainsString('FakeHealthCheck ran', $tester->getDisplay());
    }

    /**
     * @param class-string<ModuleHealthCheckInterface> $className
     */
    #[DataProvider('failingHealthChecks')]
    public function test_a_failing_health_check_keeps_text_diagnostics_running(string $className, string $name, string $error): void
    {
        $tester = $this->doctor([$className, FakeHealthCheck::class]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('module health: ' . $name, $tester->getDisplay());
        self::assertStringContainsString($error, $tester->getDisplay());
        self::assertContains('✓ module health: FakeModule', $this->statusLinesOf($tester));
        self::assertStringContainsString('cache staleness', $tester->getDisplay());
    }

    /**
     * @param class-string<ModuleHealthCheckInterface> $className
     */
    #[DataProvider('failingHealthChecks')]
    public function test_a_failing_health_check_keeps_json_diagnostics_running(string $className, string $name, string $error): void
    {
        $tester = $this->doctor([$className, FakeHealthCheck::class], ['--json' => true]);
        /** @var array{status: string, checks: list<array{name: string, status: string, details: list<string>}>} $report */
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $checks = array_column($report['checks'], null, 'name');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('error', $report['status']);
        self::assertSame('error', $checks[$name]['status']);
        self::assertStringContainsString($error, implode(' ', $checks[$name]['details']));
        self::assertSame('ok', $checks['FakeModule']['status']);
        self::assertArrayHasKey('cache staleness', $checks);
    }

    /**
     * @return iterable<string, array{class-string<ModuleHealthCheckInterface>, string, string}>
     */
    public static function failingHealthChecks(): iterable
    {
        yield 'constructor' => [NeedsPdoHealthCheck::class, 'NeedsPdoHealthCheck', 'dsn'];
        yield 'abstract' => [AbstractHealthCheck::class, 'AbstractHealthCheck', 'cannot be instantiated'];
        yield 'module name' => [ThrowingNameHealthCheck::class, ThrowingNameHealthCheck::class, 'module name unavailable'];
    }

    public function test_a_health_check_instance_is_accepted_too(): void
    {
        $tester = $this->doctor([new FakeHealthCheck()]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertContains('✓ module health: FakeModule', $this->linesOf($tester));
    }

    public function test_a_throwing_health_check_retains_its_exception_and_message_without_location_metadata(): void
    {
        $check = $this->createStub(ModuleHealthCheckInterface::class);
        $check->method('getModuleName')->willReturn('ThrowingModule');
        $check->method('checkHealth')->willThrowException(new RuntimeException('db down'));
        $tester = $this->doctor([$check]);
        $display = $tester->getDisplay();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('module health: ThrowingModule', $display);
        self::assertStringContainsString('Health check failed: db down', $display);
        self::assertStringContainsString('exception: ' . RuntimeException::class, $display);
        self::assertStringNotContainsString('file: ', $display);
        self::assertStringNotContainsString('line: ', $display);
    }

    public function test_a_degraded_check_is_a_warning_and_lists_its_metadata(): void
    {
        $tester = $this->doctor([DegradedWithMetadataHealthCheck::class]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), 'degraded is a warning, not a failure');
        $display = $tester->getDisplay();

        // A degraded check warns rather than fails, and lists its metadata --
        // including a non-scalar value, rendered as its type.
        self::assertContains('⚠ module health: DegradedModule', $this->statusLinesOf($tester));
        self::assertStringContainsString('Cache is stale', $display);
        self::assertStringContainsString('stale-entries: 42', $display);
        self::assertStringContainsString('oldest-entry: 2020-01-01', $display);
        self::assertStringContainsString('raw-payload: array', $display);
        self::assertContains('⚠ Doctor finished with warnings', $this->statusLinesOf($tester));
    }

    public function test_an_unhealthy_check_is_an_error_and_lists_its_metadata(): void
    {
        $tester = $this->doctor([UnhealthyWithMetadataHealthCheck::class]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();

        // An unhealthy check is an error, and its metadata is listed too.
        self::assertContains('✗ module health: UnhealthyMetaModule', $this->statusLinesOf($tester));
        self::assertStringContainsString('Broker unreachable', $display);
        self::assertStringContainsString('host: broker.internal', $display);
        self::assertStringContainsString('attempts: 3', $display);
        self::assertContains('✗ Doctor found errors', $this->statusLinesOf($tester));
    }

    public function test_a_degraded_check_without_metadata_only_shows_its_detail(): void
    {
        $tester = $this->doctor([DegradedWithoutMetadataHealthCheck::class]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        // With no metadata the check shows its detail and nothing more.
        self::assertContains('⚠ module health: DegradedBareModule', $this->statusLinesOf($tester));
        self::assertStringContainsString('Slow response times', $tester->getDisplay());
    }

    public function test_an_error_after_a_warning_still_fails(): void
    {
        $tester = $this->doctor([
            DegradedWithoutMetadataHealthCheck::class,
            UnhealthyHealthCheck::class,
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertContains('✗ Doctor found errors', $this->linesOf($tester));
    }

    public function test_a_warning_after_an_error_still_fails(): void
    {
        $tester = $this->doctor([
            UnhealthyHealthCheck::class,
            DegradedWithoutMetadataHealthCheck::class,
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertContains('✗ Doctor found errors', $this->linesOf($tester));
    }

    public function test_a_passing_check_after_an_error_still_fails(): void
    {
        $tester = $this->doctor([
            UnhealthyHealthCheck::class,
            FakeHealthCheck::class,
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertContains('✗ Doctor found errors', $this->linesOf($tester));
    }

    public function test_checks_for_the_same_module_are_combined_without_hiding_an_error(): void
    {
        $unhealthy = $this->createStub(ModuleHealthCheckInterface::class);
        $unhealthy->method('getModuleName')->willReturn('Orders');
        $unhealthy->method('checkHealth')->willReturn(HealthStatus::unhealthy('Database down'));

        $healthy = $this->createStub(ModuleHealthCheckInterface::class);
        $healthy->method('getModuleName')->willReturn('Orders');
        $healthy->method('checkHealth')->willReturn(HealthStatus::healthy('Queue up'));

        $tester = $this->doctor([$unhealthy, $healthy]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(1, substr_count($tester->getDisplay(), 'module health: Orders'));
        self::assertStringContainsString('[unhealthy] Database down', $tester->getDisplay());
        self::assertStringContainsString('[healthy] Queue up', $tester->getDisplay());
    }

    public function test_a_passing_check_after_a_warning_stays_a_warning(): void
    {
        $tester = $this->doctor([
            DegradedWithoutMetadataHealthCheck::class,
            FakeHealthCheck::class,
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertContains('⚠ Doctor finished with warnings', $this->linesOf($tester));
    }

    public function test_strict_turns_a_warning_into_a_failure(): void
    {
        $tester = $this->doctor([DegradedWithoutMetadataHealthCheck::class], ['--strict' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertContains('⚠ Doctor finished with warnings', $this->linesOf($tester));
    }

    public function test_strict_still_succeeds_when_everything_passes(): void
    {
        $tester = $this->doctor([FakeHealthCheck::class], ['--strict' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function test_a_stale_cache_entry_is_reported_with_its_remediation(): void
    {
        // Bootstrap before writing: the entry's filename carries the current
        // bootstrap's fingerprint (#686), which does not exist before one --
        // and under an unlucky seed this test runs first (main went red on
        // exactly that).
        $this->bootstrapDoctor([]);
        $this->writeCacheEntry('some-cache-key', 'Never\\Declared\\Klass');

        $tester = new CommandTester(new DoctorCommand());
        $tester->execute([]);

        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        // A cache entry pointing at a class that no longer exists is a warning,
        // and the check tells the user how to fix it.
        self::assertContains('⚠ cache staleness', $this->statusLinesOf($tester));
        self::assertStringContainsString(
            'missing source: some-cache-key → Never\\Declared\\Klass (source file not found)',
            $display,
        );
        self::assertStringContainsString(
            'run `vendor/bin/gacela cache:clear && vendor/bin/gacela cache:warm` to rebuild',
            $display,
        );
    }

    public function test_the_filter_argument_narrows_the_module_scoped_checks(): void
    {
        $tester = $this->doctor([], ['filter' => 'DoesNotExist']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertContains('    no modules discovered', $this->linesOf($tester));
    }

    /**
     * `--strict` already answers "did anything go wrong" with an exit code. A
     * job that wants to say *which* check, and repeat its remediation into a
     * review comment, had to parse the prose -- which is why
     * `debug:graph --check` grew `--format=json` first.
     */
    public function test_json_reports_every_check_with_its_status(): void
    {
        $display = $this->doctor([], ['--format' => 'json'])->getDisplay();

        /** @var array{status: string, checks: list<array{name: string, status: string}>} $decoded */
        $decoded = json_decode($display, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('ok', $decoded['status']);
        self::assertContains('cache staleness', array_column($decoded['checks'], 'name'));
        self::assertSame(['ok'], array_unique(array_column($decoded['checks'], 'status')));
    }

    /**
     * The status vocabulary is the enum's own values, so a consumer matching on
     * `error` is matching what `CheckStatus` already carries rather than a
     * second spelling invented for the report.
     */
    public function test_json_carries_the_failing_check_and_its_remediation(): void
    {
        $display = $this->doctor([UnhealthyHealthCheck::class], ['--format' => 'json'])->getDisplay();

        /** @var array{status: string, checks: list<array{name: string, status: string, details: list<string>, remediation: string}>} $decoded */
        $decoded = json_decode($display, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('error', $decoded['status']);

        $failing = array_values(array_filter($decoded['checks'], static fn (array $c): bool => $c['status'] === 'error'));
        self::assertNotSame([], $failing);
        self::assertNotSame([], $failing[0]['details']);
    }

    /**
     * The flag means the same thing in both formats, or a job that adds
     * `--format=json` to an existing `--only-problems` invocation quietly starts
     * reporting everything.
     */
    public function test_only_problems_narrows_the_json_too(): void
    {
        $display = $this->doctor([], ['--format' => 'json', '--only-problems' => true])->getDisplay();

        /** @var array{status: string, checks: list<mixed>} $decoded */
        $decoded = json_decode($display, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('ok', $decoded['status'], 'a clean run still reports its overall status');
        self::assertSame([], $decoded['checks']);
    }

    public function test_json_keeps_the_exit_code_the_text_format_gives(): void
    {
        self::assertSame(
            Command::FAILURE,
            $this->doctor([UnhealthyHealthCheck::class], ['--format' => 'json'])->getStatusCode(),
        );

        self::assertSame(
            Command::FAILURE,
            $this->doctor([DegradedWithoutMetadataHealthCheck::class], ['--format' => 'json', '--strict' => true])->getStatusCode(),
            'a warning still fails --strict',
        );

        self::assertSame(
            Command::SUCCESS,
            $this->doctor([DegradedWithoutMetadataHealthCheck::class], ['--format' => 'json'])->getStatusCode(),
            'and still passes without it',
        );
    }

    /**
     * Two spellings grew side by side -- `--json` where a command has exactly
     * two formats, `--format` where it has more -- and a reader who learned one
     * met "The --json option does not exist." on the other. Both work now.
     */
    public function test_json_shorthand_gives_the_same_document_as_the_format_option(): void
    {
        $shorthand = $this->doctor([], ['--json' => true])->getDisplay();
        $explicit = $this->doctor([], ['--format' => 'json'])->getDisplay();

        self::assertJson($shorthand);
        self::assertSame(
            json_decode($explicit, true, 512, JSON_THROW_ON_ERROR),
            json_decode($shorthand, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function test_json_reports_corrupt_membership_as_not_warmed(): void
    {
        $environment = getenv('APP_ENV');
        putenv('APP_ENV=prod');

        try {
            file_put_contents($this->bootstrapAttributeDoctor()->path(), "<?php return ['plugins' => [[");
            $tester = new CommandTester(new DoctorCommand());
            $tester->execute(['--json' => true]);
            self::assertSame(Command::SUCCESS, $tester->getStatusCode());
            /** @var array{checks: list<array{name: string, status: string, remediation: string}>} $report */
            $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            $checks = array_column($report['checks'], null, 'name');
            self::assertSame('warn', $checks['plugin, tag and listener attributes']['status']);
            self::assertStringContainsString('cache:warm --attributes', $checks['plugin, tag and listener attributes']['remediation']);
        } finally {
            putenv($environment === false ? 'APP_ENV' : 'APP_ENV=' . $environment);
            Gacela::resetCache();
        }
    }

    /**
     * What a forgotten `use` line in `gacela.php` leaves.
     *
     * @param array<string, bool> $input
     */
    #[TestWith([[]])]
    #[TestWith([['--json' => true]])]
    public function test_a_binding_to_a_class_that_does_not_exist_fails_the_run(array $input): void
    {
        Gacela::bootstrap(__DIR__, function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false, $this->cacheDir);
            $config->addBinding(GacelaEventInterface::class, 'App\\NoSuchClass');
        });

        $tester = new CommandTester(new DoctorCommand());

        self::assertSame(Command::FAILURE, $tester->execute($input));
        self::assertStringContainsString('Binding value class does not exist', $tester->getDisplay());
        self::assertStringContainsString('NoSuchClass', $tester->getDisplay());
    }

    /**
     * Somebody else answers for the id, so the application runs.
     */
    public function test_a_binding_that_is_never_read_does_not_fail_the_run(): void
    {
        Gacela::bootstrap(__DIR__, function (GacelaConfig $config): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false, $this->cacheDir);
            foreach (['lazy', 'defined', 'aliased'] as $id) {
                $config->addBinding($id, 'App\\NoSuchClass');
            }

            $config->addLazy('lazy', static fn (): string => 'answered');
            $config->loadDefinitions(['defined' => ['singleton' => ArrayObject::class]]);
            $config->addAlias('aliased', 'lazy');
        });

        $tester = new CommandTester(new DoctorCommand());

        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertStringNotContainsString('NoSuchClass', $tester->getDisplay());
        self::assertSame(['answered', 'answered'], [Gacela::container()->get('lazy'), Gacela::container()->get('aliased')]);
        self::assertInstanceOf(ArrayObject::class, Gacela::container()->get('defined'));
    }

    /**
     * The `--only-problems` changelog entry opens by counting the checks in
     * words -- "<N> checks is a lot of ✓ to read to find the one ⚠" -- and
     * adding a check makes that wrong. It had been wrong twice before this
     * guard: #796 took it to thirteen and #797 to fourteen, both caught by
     * hand, both while still in `## Unreleased` and shipping.
     *
     * #798 guarded the sibling count in `docs/cli.md` and deliberately left
     * this one alone, because it needed the number of checks the command
     * actually registers and coupling a text assertion to the command looked
     * fragile. `doctor --json` removed that objection: the count is a field in
     * a document now.
     */
    public function test_the_changelog_counts_the_checks_doctor_actually_runs(): void
    {
        /** @var array{checks: list<mixed>} $report */
        $report = json_decode($this->doctor([], ['--json' => true])->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $actual = count($report['checks']);

        $words = [
            10 => 'Ten', 11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen', 14 => 'Fourteen',
            15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Seventeen', 18 => 'Eighteen',
            19 => 'Nineteen', 20 => 'Twenty', 21 => 'Twenty-one', 22 => 'Twenty-two', 23 => 'Twenty-three',
            24 => 'Twenty-four',
        ];
        self::assertArrayHasKey($actual, $words, 'the doctor grew past the words this test knows');

        $changelog = (string) file_get_contents(__DIR__ . '/../../../../CHANGELOG.md');

        self::assertMatchesRegularExpression(
            '/^- Print only the checks that found something with `doctor --only-problems`\. ' . $words[$actual] . ' checks/m',
            $changelog,
            sprintf('doctor runs %d checks; the --only-problems changelog entry says otherwise', $actual),
        );
    }

    private function writeCacheEntry(string $key, string $className): void
    {
        file_put_contents(
            AbstractPhpFileCache::absoluteFilename(
                $this->cacheDir,
                ClassNamePhpCache::FILENAME,
                __DIR__,
                ClassResolverCache::bootstrapFingerprint(),
            ),
            sprintf("<?php\n\nreturn %s;\n", var_export([$key => $className], true)),
        );
    }

    /**
     * @param list<object|string> $healthChecks
     * @param array<string, bool|string> $input
     */
    private function doctor(array $healthChecks, array $input = []): CommandTester
    {
        $this->bootstrapDoctor($healthChecks);

        $tester = new CommandTester(new DoctorCommand());
        $tester->execute($input);

        return $tester;
    }

    /**
     * @param list<object|string> $healthChecks
     */
    private function bootstrapDoctor(array $healthChecks): void
    {
        $cacheDir = $this->cacheDir;

        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($healthChecks, $cacheDir): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false, $cacheDir);
            foreach ($healthChecks as $healthCheck) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $config->addHealthCheck($healthCheck);
            }
        });
    }

    private function bootstrapAttributeDoctor(): MembershipCache
    {
        $cacheDir = $this->cacheDir;
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Framework' . DIRECTORY_SEPARATOR . 'PluginAttribute';
        Gacela::bootstrap($root, static function (GacelaConfig $config) use ($cacheDir): void {
            $config->resetInMemoryCache();
            $config->setFileCache(true, $cacheDir);
            $config->setProjectNamespaces(['GacelaTest\\Feature\\Framework\\PluginAttribute\\Checkout']);
            $config->addPluginStack(Discount::class, []);
        });
        $config = Config::getInstance();

        return MembershipCache::forScan($cacheDir, $config->getAppRootDir(), $config->getSetupGacela()->getAppModulePaths(), $config->getSetupGacela()->getProjectNamespaces());
    }

    /**
     * The status lines only: which checks ran, how each came out, and the verdict.
     * Keeps the assertions off the separators, blank lines and indentation around them.
     *
     * @return list<string>
     */
    private function statusLinesOf(CommandTester $tester): array
    {
        return array_values(array_filter(
            $this->linesOf($tester),
            static fn (string $line): bool => preg_match('/^[✓⚠✗] /u', $line) === 1,
        ));
    }

    /**
     * @return list<string>
     */
    private function linesOf(CommandTester $tester): array
    {
        return array_map(
            rtrim(...),
            explode("\n", $tester->getDisplay()),
        );
    }
}
