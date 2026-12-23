<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Framework\PackageDiscovery;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Bootstrap\Package\PackageConfigCache;
use Gacela\Framework\Bootstrap\Package\PackageDiscoveryRegistry;
use Gacela\Framework\Bootstrap\Package\PackageRefusal;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Gacela;
use GacelaTest\Feature\Framework\PackageDiscovery\App\Auditing\AuditingFacade;
use GacelaTest\Feature\Framework\PackageDiscovery\App\Auditing\AuditingFactory;
use GacelaTest\Feature\Framework\PackageDiscovery\App\BootLog;
use GacelaTest\Feature\Framework\PackageDiscovery\Packages\AuditTrail\AuditRecorder;
use GacelaTest\Feature\Framework\PackageDiscovery\Packages\AuditTrail\AuditSinkInterface;
use GacelaTest\Feature\Framework\PackageDiscovery\Packages\ClaimsNamespace\Auditing\AuditingFactory as PackageAuditingFactory;
use GacelaTest\Feature\Framework\PackageDiscovery\Support\InstalledPackages;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function array_map;
use function is_file;

/**
 * A package contributes to an application by being installed.
 *
 * Every test here asserts something the application's own `gacela.php` never
 * mentions the package to get -- which is the whole claim.
 */
final class PackageDiscoveryTest extends TestCase
{
    private InstalledPackages $installed;

    protected function setUp(): void
    {
        // A bootstrap without a closure keeps what an earlier test resolved, and
        // one that looks for modules below `tests/` resolves this fixture too.
        Gacela::resetCache();
        $this->installed = new InstalledPackages();
        AuditRecorder::reset();
        BootLog::reset();
    }

    protected function tearDown(): void
    {
        $this->installed->remove();
        Gacela::resetCache();
    }

    public function test_an_installed_package_contributes_without_the_project_naming_it(): void
    {
        $this->installed->install(['AuditTrail']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                // Nothing about any package. That is the point.
                $config->setProjectNamespaces(['GacelaTest\Feature\Framework\PackageDiscovery\App']);
            };
            PHP);

        $this->bootstrap();

        // The plugin stack: the member the package put on its own extension
        // point runs when the application's module reads the stack.
        Gacela::getRequired(AuditingFacade::class)->announce('invoice issued');

        // The listener: registered by the package's config, fired by the
        // framework at the end of the same bootstrap.
        self::assertSame(['booted', 'log: invoice issued'], AuditRecorder::records());

        // A config key the package declared, readable like any other.
        self::assertTrue(Config::getInstance()->getBool('audit.enabled'));

        // The package's own default answers, so the test below -- where the
        // project replaces it -- is about the project winning rather than about
        // the project being the only one who ever bound anything.
        self::assertSame('file (the package default)', Gacela::getRequired(AuditSinkInterface::class)->label());
    }

    public function test_the_project_has_the_last_word_on_a_binding_the_package_set(): void
    {
        $this->installed->install(['AuditTrail']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;
            use GacelaTest\Feature\Framework\PackageDiscovery\App\ProjectAuditSink;
            use GacelaTest\Feature\Framework\PackageDiscovery\Packages\AuditTrail\AuditSinkInterface;

            return static function (GacelaConfig $config): void {
                $config->addBinding(AuditSinkInterface::class, ProjectAuditSink::class);
            };
            PHP);

        $this->bootstrap();

        self::assertSame('the project decided', Gacela::getRequired(AuditSinkInterface::class)->label());
    }

    /**
     * `bin/gacela` bootstraps this way, and so does an application whose whole
     * configuration is in `gacela.php`.
     */
    public function test_the_project_has_the_last_word_without_a_bootstrap_closure(): void
    {
        $this->installed->install(['AuditTrail']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;
            use GacelaTest\Feature\Framework\PackageDiscovery\App\ProjectAuditSink;
            use GacelaTest\Feature\Framework\PackageDiscovery\Packages\AuditTrail\AuditSinkInterface;

            return static function (GacelaConfig $config): void {
                $config->setFileCache(false);
                $config->addBinding(AuditSinkInterface::class, ProjectAuditSink::class);
                $config->addAppConfigKeyValue('audit.enabled', false);
            };
            PHP);

        Gacela::bootstrap($this->installed->appRoot);

        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());
        self::assertSame('the project decided', Gacela::getRequired(AuditSinkInterface::class)->label());
        self::assertFalse(Config::getInstance()->getBool('audit.enabled'));
    }

    /**
     * The package runs before the file of the project is merged, and still
     * reads what that file hands over.
     */
    public function test_a_package_reads_an_external_service_of_the_project(): void
    {
        $this->installed->install(['ReadsProjectService']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                $config->addExternalService('project.clock', new DateTimeImmutable('2001-01-01'));
            };
            PHP);

        Gacela::bootstrap($this->installed->appRoot);
        self::assertSame('2001', Config::getInstance()->get('package.saw'));

        $this->bootstrap();
        self::assertSame('2001', Config::getInstance()->get('package.saw'));
    }

    /**
     * The first namespace that has the class wins, unlike everything else that
     * a package and the project both declare.
     *
     * @param class-string $expected
     */
    #[TestWith(['PackageDiscovery\App', AuditingFactory::class], 'the project has the class')]
    #[TestWith(['PackageDiscovery\Other', PackageAuditingFactory::class], 'only the package has it')]
    public function test_the_namespace_of_a_package_is_searched_after_the_project(string $namespace, string $expected): void
    {
        $this->installed->install(['ClaimsNamespace']);
        $this->installed->writeGacelaPhp(<<<PHP
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig \$config): void {
                \$config->setFileCache(false);
                \$config->setProjectNamespaces(['GacelaTest\\Feature\\Framework\\{$namespace}']);
            };
            PHP);

        Gacela::bootstrap($this->installed->appRoot);
        self::assertInstanceOf($expected, (new AuditingFacade())->getFactory(), 'without a closure');

        $this->bootstrap();
        self::assertInstanceOf($expected, (new AuditingFacade())->getFactory(), 'with a closure');
    }

    public function test_dont_discover_in_the_bootstrap_closure_refuses_a_package(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);

        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->dontDiscover(['gacela-fixture/legacy-numbering']);
        });

        self::assertTrue(Config::getInstance()->getBool('audit.enabled'));
        self::assertNull(Config::getInstance()->get('legacy.numbering', null));
        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());
        self::assertSame([PackageRefusal::OptedOut], $this->refusalReasons());
    }

    /**
     * The refusal applies to the package it names and stops there: the packages
     * installed after it are read exactly as if the entry were not written.
     */
    public function test_refusing_the_first_installed_package_leaves_the_rest_discovered(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);

        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->dontDiscover(['gacela-fixture/audit-trail']);
        });

        self::assertSame(['gacela-fixture/legacy-numbering'], $this->discoveredNames());
        self::assertSame('roman', Config::getInstance()->get('legacy.numbering'));
        self::assertNull(Config::getInstance()->get('audit.enabled', null));
    }

    /**
     * Two packages declaring the same thing: the later-installed one wins, and
     * the project is still merged after both.
     *
     * Worth pinning because it is also the warning in `docs/packages.md` --
     * installed order is Composer's, decided by the dependency graph and by when
     * things were added to `composer.json`, and no application controls it. A
     * package that needs to win must not rely on this.
     */
    public function test_between_two_packages_the_later_installed_one_wins(): void
    {
        $this->installed->install(['AuditTrail', 'AuditOverride']);

        $this->bootstrap();

        self::assertSame(
            ['gacela-fixture/audit-trail', 'gacela-fixture/audit-override'],
            $this->discoveredNames(),
        );
        self::assertFalse(Config::getInstance()->getBool('audit.enabled'));
        self::assertSame(
            'the later-installed package decided',
            Gacela::getRequired(AuditSinkInterface::class)->label(),
        );
    }

    public function test_installing_the_same_two_packages_the_other_way_round_reverses_the_answer(): void
    {
        $this->installed->install(['AuditOverride', 'AuditTrail']);

        $this->bootstrap();

        self::assertSame(
            ['gacela-fixture/audit-override', 'gacela-fixture/audit-trail'],
            $this->discoveredNames(),
        );
        self::assertTrue(Config::getInstance()->getBool('audit.enabled'));
        self::assertSame(
            'file (the package default)',
            Gacela::getRequired(AuditSinkInterface::class)->label(),
        );
    }

    /**
     * The registry describes the boot that just discovered, not every boot the
     * process has seen -- so a second application, with other packages installed
     * against it, replaces the answer instead of appending to it. What `doctor`
     * and `debug:container` read afterwards is one application's packages.
     *
     * Two roots rather than two bootstraps of one, because the merged
     * configuration is memoized per root and a second bootstrap of the same one
     * discovers nothing. And neither of them clears the in-memory caches, so the
     * clearing under test is the one discovery does for itself: nothing may be
     * left to a caller that a production bootstrap does not have to make.
     */
    public function test_discovering_for_another_application_replaces_the_answer(): void
    {
        $this->installed->install(['MissingConfig', 'AuditTrail']);
        Gacela::bootstrap($this->installed->appRoot, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
        });

        $other = new InstalledPackages();

        try {
            $other->install(['LegacyNumbering']);
            Gacela::bootstrap($other->appRoot, static function (GacelaConfig $config): void {
                $config->setFileCache(false);
            });

            self::assertSame(['gacela-fixture/legacy-numbering'], $this->discoveredNames());
            self::assertSame([], $this->refusalReasons());
        } finally {
            $other->remove();
        }
    }

    /**
     * `Gacela::resetCache()` drops the merged configuration the registry
     * describes, so the registry goes with it. One surviving the other is
     * `debug:container` and `doctor` describing packages that are in no
     * configuration this process still holds.
     */
    public function test_resetting_the_caches_forgets_what_was_discovered(): void
    {
        $this->installed->install(['MissingConfig', 'AuditTrail']);
        $this->bootstrap();

        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());

        Gacela::resetCache();

        self::assertSame([], PackageDiscoveryRegistry::discovered());
        self::assertSame([], PackageDiscoveryRegistry::refused());
        self::assertFalse(PackageDiscoveryRegistry::isDisabled());
    }

    /**
     * The harder half: `gacela.php` is read *after* the packages are merged, so
     * an opt-out written there is only in time because the file is read for the
     * opt-out before any package's code runs.
     */
    public function test_dont_discover_in_gacela_php_refuses_a_package(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                $config->dontDiscover(['gacela-fixture/legacy-numbering']);
            };
            PHP);

        $this->bootstrap();

        self::assertNull(Config::getInstance()->get('legacy.numbering', null));
        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());
    }

    public function test_dont_discover_everything_reads_no_package_at_all(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);

        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->dontDiscover(['*']);
        });

        self::assertSame([], $this->discoveredNames());
        self::assertTrue(PackageDiscoveryRegistry::isDisabled());
        // Nothing to list as refused: no declaration was read to name.
        self::assertSame([], PackageDiscoveryRegistry::refused());
        self::assertNull(Config::getInstance()->get('audit.enabled', null));
    }

    /**
     * Two opt-outs from two sources are two refusals, not the later one winning.
     */
    public function test_opt_outs_accumulate_across_the_closure_and_gacela_php(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                $config->dontDiscover(['gacela-fixture/legacy-numbering']);
            };
            PHP);

        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->dontDiscover(['gacela-fixture/audit-trail']);
        });

        self::assertSame([], $this->discoveredNames());
    }

    public function test_opt_outs_accumulate_within_one_file(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                $config->dontDiscover(['gacela-fixture/audit-trail']);
                $config->dontDiscover(['gacela-fixture/legacy-numbering']);
            };
            PHP);

        $this->bootstrap();

        self::assertSame([], $this->discoveredNames());
        self::assertSame([PackageRefusal::OptedOut, PackageRefusal::OptedOut], $this->refusalReasons());
    }

    public function test_a_declared_config_that_is_not_there_does_not_stop_the_boot(): void
    {
        $this->installed->install(['MissingConfig', 'AuditTrail']);

        $this->bootstrap();

        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());
        self::assertSame([PackageRefusal::MissingFile], $this->refusalReasons());
    }

    public function test_a_config_that_does_not_return_a_callable_does_not_stop_the_boot(): void
    {
        $this->installed->install(['NotCallable', 'AuditTrail']);

        $this->bootstrap();

        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());
        self::assertSame([PackageRefusal::NotCallable], $this->refusalReasons());
    }

    /**
     * The merge order, seen from a listener the application registered -- which
     * only works because the event is dispatched once the whole configuration is
     * assembled.
     */
    public function test_the_merge_order_is_observable_from_the_projects_own_listener(): void
    {
        $this->installed->install(['AuditTrail', 'LegacyNumbering']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;
            use Gacela\Framework\Event\Bootstrap\PackageConfigMergedEvent;
            use GacelaTest\Feature\Framework\PackageDiscovery\App\BootLog;

            return static function (GacelaConfig $config): void {
                $config->registerSpecificListener(
                    PackageConfigMergedEvent::class,
                    static fn (PackageConfigMergedEvent $event): null => BootLog::recordMerge($event),
                );
            };
            PHP);

        $this->bootstrap();

        self::assertSame(
            ['1 gacela-fixture/audit-trail', '2 gacela-fixture/legacy-numbering'],
            BootLog::lines(),
        );
    }

    public function test_a_reset_asked_for_in_gacela_php_announces_each_package_once(): void
    {
        $this->installed->install(['AuditTrail']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;
            use Gacela\Framework\Event\Bootstrap\PackageConfigMergedEvent;
            use GacelaTest\Feature\Framework\PackageDiscovery\App\BootLog;

            return static function (GacelaConfig $config): void {
                $config->resetInMemoryCache();
                $config->setFileCache(false);
                $config->registerSpecificListener(
                    PackageConfigMergedEvent::class,
                    static fn (PackageConfigMergedEvent $event): null => BootLog::recordMerge($event),
                );
            };
            PHP);

        Gacela::bootstrap($this->installed->appRoot, static function (GacelaConfig $config): void {});

        self::assertSame(['1 gacela-fixture/audit-trail'], BootLog::lines());
    }

    public function test_the_resolved_list_is_written_to_the_cache_directory(): void
    {
        $this->installed->install(['AuditTrail']);
        $cacheDir = $this->installed->cacheDir();
        $cacheFile = (new PackageConfigCache($cacheDir, $this->installed->appRoot))->path();
        $this->installed->alsoRemove($cacheFile);

        $this->bootstrap(static function (GacelaConfig $config) use ($cacheDir): void {
            $config->enableFileCache($cacheDir);
        });

        self::assertTrue(is_file($cacheFile), 'the resolved list was not cached');

        $cached = (array) require $cacheFile;

        self::assertSame(
            [[
                'name' => 'gacela-fixture/audit-trail',
                'declaredPath' => 'config/gacela.php',
                'configFile' => $this->auditTrailConfigFile(),
                'sources' => ['GacelaTest\\Feature\\Framework\\PackageDiscovery\\Packages\\AuditTrail\\' => [__DIR__ . DIRECTORY_SEPARATOR . 'Packages' . DIRECTORY_SEPARATOR . 'AuditTrail' . DIRECTORY_SEPARATOR . 'src']],
            ]],
            $cached['packages'],
        );
    }

    /**
     * An application root that Composer never installed against.
     */
    public function test_without_installed_json_nothing_is_discovered_and_nothing_complains(): void
    {
        $this->bootstrap();

        self::assertSame([], $this->discoveredNames());
        self::assertSame([], PackageDiscoveryRegistry::refused());
        self::assertFalse(PackageDiscoveryRegistry::isDisabled());
    }

    /**
     * A root with no manifest is the one path that never reaches discovery, so
     * it is the one that has to clear the registry itself: without that, the
     * packages of the *previous* application are still standing there, and
     * `debug:container` under this one attributes bindings to packages it never
     * installed.
     */
    public function test_an_application_with_no_manifest_forgets_the_previous_ones_packages(): void
    {
        $this->installed->install(['AuditTrail']);
        Gacela::bootstrap($this->installed->appRoot, static function (GacelaConfig $config): void {
            $config->setFileCache(false);
        });

        self::assertSame(['gacela-fixture/audit-trail'], $this->discoveredNames());

        $bare = new InstalledPackages();

        try {
            Gacela::bootstrap($bare->appRoot, static function (GacelaConfig $config): void {
                $config->setFileCache(false);
            });

            self::assertSame([], $this->discoveredNames());
        } finally {
            $bare->remove();
        }
    }

    /**
     * The same root, with the switch thrown: no manifest is answered before the
     * opt-out is even looked at, so nothing is read and nothing is reported as
     * having been refused.
     *
     * `discoveryDisabled` stays false on purpose. It is what makes `doctor` say
     * "%d package(s) declare a config and none was read" and `debug:container`
     * print the same, both about declarations -- and there are none here. What
     * happened to this application is that there was nothing to discover, which
     * is what the report says instead.
     */
    public function test_refusing_everything_under_a_root_with_no_manifest_reports_nothing_to_discover(): void
    {
        $this->bootstrap(static function (GacelaConfig $config): void {
            $config->dontDiscover(['*']);
        });

        self::assertSame([], $this->discoveredNames());
        self::assertSame([], PackageDiscoveryRegistry::refused());
        self::assertFalse(PackageDiscoveryRegistry::isDisabled());
    }

    /**
     * Neither the application nor the package's own `gacela.php` names the
     * channel: its `#[Plugin]` is read from the package's psr-4 directory.
     */
    public function test_a_package_contributes_a_plugin_by_attribute_alone(): void
    {
        $this->installed->install(['AuditTrail', 'AuditArchive']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                $config->setProjectNamespaces(['GacelaTest\Feature\Framework\PackageDiscovery\App']);
            };
            PHP);

        $this->bootstrap();
        Gacela::getRequired(AuditingFacade::class)->announce('invoice issued');

        self::assertSame(['booted', 'log: invoice issued', 'archive: invoice issued'], AuditRecorder::records());
    }

    /**
     * Read inside the package's own namespace: `projectNamespaces` narrows the
     * application, not what a package ships.
     */
    public function test_a_refused_package_contributes_no_attribute_member(): void
    {
        $this->installed->install(['AuditTrail', 'AuditArchive']);
        $this->installed->writeGacelaPhp(<<<'PHP'
            use Gacela\Framework\Bootstrap\GacelaConfig;

            return static function (GacelaConfig $config): void {
                $config->setProjectNamespaces(['GacelaTest\Feature\Framework\PackageDiscovery\App']);
                $config->dontDiscover(['gacela-fixture/audit-archive']);
            };
            PHP);

        $this->bootstrap();
        Gacela::getRequired(AuditingFacade::class)->announce('invoice issued');

        self::assertSame(['booted', 'log: invoice issued'], AuditRecorder::records());
    }

    private function bootstrap(?callable $extra = null): void
    {
        Gacela::bootstrap($this->installed->appRoot, static function (GacelaConfig $config) use ($extra): void {
            $config->resetInMemoryCache();
            $config->setFileCache(false);

            if ($extra !== null) {
                $extra($config);
            }
        });
    }

    /**
     * @return list<string>
     */
    private function discoveredNames(): array
    {
        return array_map(
            static fn (object $package): string => (string) $package->name,
            PackageDiscoveryRegistry::discovered(),
        );
    }

    /**
     * @return list<PackageRefusal>
     */
    private function refusalReasons(): array
    {
        return array_map(
            static fn (object $package): PackageRefusal => $package->reason,
            PackageDiscoveryRegistry::refused(),
        );
    }

    private function auditTrailConfigFile(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Packages' . DIRECTORY_SEPARATOR . 'AuditTrail'
            . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'gacela.php';
    }
}
