<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\FileContent;

use DOMDocument;
use DOMElement;

use function class_exists;
use function explode;
use function file_get_contents;
use function glob;
use function in_array;
use function is_file;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function ltrim;
use function preg_match;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strpos;
use function substr;
use function trim;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;

/**
 * Which directories a plain `phpunit` runs, by the configuration of a project.
 */
final class TestSuiteDirectories
{
    /** In the order PHPUnit looks for them. */
    private const CONFIG_FILES = ['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'];

    public function __construct(
        private readonly string $rootDir,
    ) {
    }

    /**
     * The configuration file with which PHPUnit leaves the directory out. Null
     * when it runs it, and when there is no such file to tell.
     *
     * @param string $directory absolute, or relative to the project root
     */
    public function fileWithout(string $directory): ?string
    {
        $target = realpath($this->rootDir . DIRECTORY_SEPARATOR . $directory) ?: realpath($directory);
        if ($target === false || !class_exists(DOMDocument::class)) {
            return null;
        }

        foreach (self::CONFIG_FILES as $file) {
            $path = $this->rootDir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                continue;
            }

            $directories = $this->directoriesIn((string) file_get_contents($path));
            if ($directories === null) {
                return null;
            }

            foreach ($directories as $listed) {
                if ($this->covers($listed, $target)) {
                    return null;
                }
            }

            return $file;
        }

        return null;
    }

    /**
     * @return list<string>|null null for a file that is not well-formed
     */
    private function directoriesIn(string $xml): ?array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $isLoaded = $xml !== '' && $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$isLoaded || !$document->documentElement instanceof DOMElement) {
            return null;
        }

        $default = $document->documentElement->getAttribute('defaultTestSuite');
        $run = $default === '' ? null : explode(',', $default);

        $directories = [];
        /** @var DOMElement $suite */
        foreach ($document->getElementsByTagName('testsuite') as $suite) {
            if ($run !== null && !in_array($suite->getAttribute('name'), $run, true)) {
                continue;
            }

            /** @var DOMElement $directory */
            foreach ($suite->getElementsByTagName('directory') as $directory) {
                $directories[] = trim($directory->textContent);
            }
        }

        return $directories;
    }

    private function covers(string $listed, string $target): bool
    {
        $path = preg_match('~^(?:[a-zA-Z]:)?[/\\\\]~', $listed) === 1 ? $listed : $this->rootDir . DIRECTORY_SEPARATOR . $listed;

        // Nothing matches either when the root itself reads as a pattern.
        foreach ($this->expand($path) ?: [$path] as $match) {
            $directory = realpath($match);
            if ($directory !== false && str_starts_with($target . DIRECTORY_SEPARATOR, rtrim($directory, '/\\') . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * As PHPUnit does: `*` is one directory, and `**` any number of them.
     *
     * @return list<string>
     */
    private function expand(string $pattern): array
    {
        $position = strpos($pattern, '**');
        if ($position === false) {
            return glob($pattern, GLOB_ONLYDIR) ?: [];
        }

        $above = substr($pattern, 0, $position);
        $below = ltrim(substr($pattern, $position + 2), '/');
        $directories = $this->expand($above . $below);
        while ((glob($above . '*', GLOB_ONLYDIR) ?: []) !== []) {
            $above .= '*/';
            $directories = [...$directories, ...$this->expand($above . $below)];
        }

        return $directories;
    }
}
