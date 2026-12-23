<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\FileContent;

use DOMDocument;
use DOMElement;

use function class_exists;
use function explode;
use function file_get_contents;
use function in_array;
use function is_file;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function preg_match;
use function preg_quote;
use function realpath;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;
use function trim;

use const DIRECTORY_SEPARATOR;

/**
 * Which directories the test suites in the PHPUnit configuration of a project
 * cover. In doubt the answer is that one of them does, because advice that is
 * wrong is worse than none.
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
     * The configuration file whose test suites leave the directory out. Null
     * when one of them covers it, and when there is no such file to tell.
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

    /**
     * PHPUnit reads `*` as one directory and `**` as any number of them.
     */
    private function covers(string $listed, string $target): bool
    {
        $listed = str_replace('\\', '/', $listed);
        $target = str_replace('\\', '/', $target) . '/';
        $isAbsolute = preg_match('~^(?:[a-zA-Z]:)?/~', $listed) === 1;

        $directory = realpath($isAbsolute ? $listed : $this->rootDir . DIRECTORY_SEPARATOR . $listed);
        if ($directory !== false) {
            return str_starts_with($target, rtrim(str_replace('\\', '/', $directory), '/') . '/');
        }

        if (!$isAbsolute) {
            $root = str_replace('\\', '/', (string) realpath($this->rootDir)) . '/';
            if (!str_starts_with($target, $root)) {
                return false;
            }

            $target = substr($target, strlen($root));
            $listed = str_starts_with($listed, './') ? substr($listed, 2) : $listed;
        }

        $pattern = strtr(preg_quote(rtrim($listed, '/'), '~'), [
            '/\*\*' => '(?:/.*)?',
            '\*\*' => '.*',
            '\*' => '[^/]*',
            '\?' => '[^/]',
        ]);

        return preg_match('~^' . $pattern . '/~', $target) === 1;
    }
}
