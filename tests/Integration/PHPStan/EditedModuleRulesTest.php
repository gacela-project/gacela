<?php

declare(strict_types=1);

namespace GacelaTest\Integration\PHPStan;

use GacelaTest\Feature\Util\DirectoryUtil;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function fclose;
use function file_put_contents;
use function getenv;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function realpath;
use function sprintf;
use function str_replace;
use function stream_get_contents;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * Runs PHPStan twice over one project with the shipped config, and keeps its
 * result cache in between, as a developer does.
 */
#[RequiresMethod(ResultCacheMetaExtension::class, 'getKey')]
final class EditedModuleRulesTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';

    private string $project = '';

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gacela-edited-rules-' . bin2hex(random_bytes(4));

        $this->write('src/Billing/BillingFacade.php', '<?php namespace App\Billing; final class BillingFacade {}');
        $this->write('src/Cart/Cart.php', '<?php namespace App\Cart; use App\Billing\BillingFacade; final class Cart { public ?BillingFacade $billing = null; }');
        $this->write('phpstan.neon', sprintf(<<<'NEON'
            includes:
                - %s/phpstan-gacela.neon
            parameters:
                level: 0
                tmpDir: cache
                paths:
                    - src
            services:
                -
                    class: Gacela\PHPStan\Rules\DeclaredModuleDependencyRule
                    tags: [phpstan.rules.rule]
                    arguments:
                        rootNamespace: App
                        rulesFile: %%currentWorkingDirectory%%/module-rules.json
            NEON, str_replace('\\', '/', (string) realpath(self::REPOSITORY))));
    }

    protected function tearDown(): void
    {
        DirectoryUtil::removeDir($this->project);
    }

    public function test_the_findings_follow_an_edit_of_the_rules(): void
    {
        $this->write('module-rules.json', '{"rules": []}');
        self::assertStringNotContainsString('must not depend on', $this->analyse());

        $this->writeReason('the first reason');
        self::assertStringContainsString('the first reason', $this->analyse());

        $this->writeReason('the second reason');
        self::assertStringContainsString('the second reason', $this->analyse());
    }

    private function writeReason(string $reason): void
    {
        $this->write('module-rules.json', sprintf('{"rules": [{"from": "App\\\\Cart", "deny": ["App\\\\Billing"], "reason": "%s"}]}', $reason));
    }

    private function write(string $file, string $contents): void
    {
        $path = $this->project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }

        file_put_contents($path, $contents);
    }

    private function analyse(): string
    {
        $process = proc_open(
            [PHP_BINARY, self::REPOSITORY . '/vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=raw', '--memory-limit=1G'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->project,
            // Under coverage PHPStan runs out of memory.
            ['XDEBUG_MODE' => 'off'] + getenv(),
        );
        self::assertTrue(is_resource($process));

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $output;
    }
}
