<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\FileContent\StubFiles;
use Gacela\Framework\Cache\GlobLiteral;

use function count;
use function file_get_contents;
use function glob;
use function in_array;
use function is_dir;
use function is_file;
use function is_string;
use function sprintf;
use function str_contains;
use function str_replace;
use function strlen;
use function substr;

/**
 * Checks the stubs a project published: one that lost a placeholder generates a
 * broken class, and one with a name the scaffolder does not read has no effect.
 */
final class StubHealthCheck implements HealthCheck
{
    /** @var list<string> */
    private const REQUIRED_PLACEHOLDERS = ['$NAMESPACE$', '$CLASS_NAME$'];

    /**
     * @param array<string, string> $published stub file (relative) => contents
     * @param list<string> $declaredKinds the kinds this project declared, whose stubs the scaffolder also reads
     */
    public function __construct(
        private readonly string $stubsDir,
        private readonly array $published,
        private readonly array $declaredKinds = [],
    ) {
    }

    public function name(): string
    {
        return 'published stubs';
    }

    public function run(): CheckResult
    {
        if (!is_dir($this->stubsDir)) {
            return CheckResult::ok($this->name(), 'no stubs published — the built-in templates are in use');
        }

        $problems = $this->problems();
        if ($problems === []) {
            return CheckResult::ok($this->name(), sprintf('%d published stub(s), all usable', count($this->published)));
        }

        return CheckResult::warn(
            $this->name(),
            $problems,
            'Fix the stub, or delete it to fall back to the built-in template.',
        );
    }

    /**
     * Every file actually published, unknown names included.
     *
     * @param list<string> $declaredKinds
     *
     * @return array<string, string> stub file (relative) => contents
     */
    public static function readPublished(string $stubsDir, array $declaredKinds = []): array
    {
        if (!is_dir($stubsDir)) {
            return [];
        }

        $published = [];

        foreach ([...StubFiles::all($declaredKinds), ...self::strayFiles($stubsDir, $declaredKinds)] as $stubFile) {
            $path = $stubsDir . '/' . $stubFile;
            if (!is_file($path)) {
                continue;
            }

            $contents = file_get_contents($path);
            $published[$stubFile] = is_string($contents) ? $contents : '';
        }

        return $published;
    }

    /**
     * @return list<string>
     */
    private function problems(): array
    {
        $known = StubFiles::all($this->declaredKinds);
        $problems = [];

        foreach ($this->published as $stubFile => $contents) {
            if (!in_array($stubFile, $known, true)) {
                $problems[] = sprintf(
                    '%s matches no template the scaffolder reads, so editing it changes nothing',
                    $stubFile,
                );
                continue;
            }

            foreach (self::REQUIRED_PLACEHOLDERS as $placeholder) {
                if (!str_contains($contents, $placeholder)) {
                    $problems[] = sprintf('%s no longer contains %s, so it would generate a broken class', $stubFile, $placeholder);
                }
            }
        }

        return $problems;
    }

    /**
     * @param list<string> $declaredKinds
     *
     * @return list<string>
     */
    private static function strayFiles(string $stubsDir, array $declaredKinds): array
    {
        $stray = [];
        $escapedDirectory = GlobLiteral::escape($stubsDir);

        foreach ([...(glob($escapedDirectory . '/*.txt') ?: []), ...(glob($escapedDirectory . '/*/*.txt') ?: [])] as $path) {
            // glob() uses the platform's separator, the names compared use '/'.
            $relative = str_replace('\\', '/', substr($path, strlen($stubsDir) + 1));

            if (!in_array($relative, StubFiles::all($declaredKinds), true)) {
                $stray[] = $relative;
            }
        }

        return $stray;
    }
}
