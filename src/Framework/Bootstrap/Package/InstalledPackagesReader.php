<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap\Package;

use function array_values;
use function file_get_contents;
use function filemtime;
use function filesize;
use function is_array;
use function is_file;
use function json_decode;
use function sprintf;
use function str_contains;
use function strlen;
use function strpos;
use function strspn;

/**
 * The one reader of `vendor/composer/installed.json`, for package discovery and
 * for `doctor`. That file says what is installed; `composer.lock` also lists
 * what `--no-dev` left out.
 *
 * An absent, unreadable or malformed file gives null: there is nothing to read.
 */
final class InstalledPackagesReader
{
    public function __construct(
        private readonly string $appRootDir,
    ) {
    }

    /**
     * Where Composer writes it.
     */
    public function path(): string
    {
        return $this->appRootDir
            . DIRECTORY_SEPARATOR . 'vendor'
            . DIRECTORY_SEPARATOR . 'composer'
            . DIRECTORY_SEPARATOR . 'installed.json';
    }

    /**
     * Every installed package, as Composer recorded it.
     *
     * @return list<mixed>|null
     */
    public function read(): ?array
    {
        $contents = $this->contents();

        return $contents === null ? null : $this->decode($contents);
    }

    /**
     * The same, or an empty list when no package has the key anywhere. Searching
     * the text for the key is about ten times faster than decoding the file, which
     * every bootstrap without a file cache would do.
     *
     * @param string $key made of the letters a to z: JSON can spell others in
     *                    ways that the search does not know
     *
     * @return list<mixed>|null
     */
    public function readWhenAnyHas(string $key): ?array
    {
        $contents = $this->contents();
        if ($contents === null) {
            return null;
        }

        return $this->mayHaveKey($key, $contents) ? $this->decode($contents) : [];
    }

    /**
     * Size and modification time of the file, or null when there is none. Not a
     * hash, which would mean reading the whole file on every boot.
     */
    public function fingerprint(): ?string
    {
        $path = $this->path();

        if (!is_file($path)) {
            return null;
        }

        $modifiedAt = filemtime($path);
        $size = filesize($path);

        if ($modifiedAt === false || $size === false) {
            return null;
        }

        return sprintf('%d-%d', $modifiedAt, $size);
    }

    /**
     * Not a regular expression: where its compiler is turned off, one costs as
     * much as decoding.
     */
    private function mayHaveKey(string $key, string $json): bool
    {
        $at = -1;
        while (($at = strpos($json, $key . '"', $at + 1)) !== false) {
            $after = $at + strlen($key) + 1;
            if ($at > 0 && $json[$at - 1] === '"' && ($json[$after + strspn($json, " \t\n\r", $after)] ?? '') === ':') {
                return true;
            }
        }

        // JSON may also spell a letter as `\u0067`. Composer does not.
        return str_contains($json, '\u006') || str_contains($json, '\u007');
    }

    private function contents(): ?string
    {
        $path = $this->path();
        $contents = is_file($path) ? file_get_contents($path) : false;

        return $contents === false ? null : $contents;
    }

    /**
     * @return list<mixed>|null
     */
    private function decode(string $contents): ?array
    {
        /** @var mixed $decoded */
        $decoded = json_decode($contents, true);

        if (!is_array($decoded)) {
            return null;
        }

        /** @var mixed $packages */
        $packages = $decoded['packages'] ?? $decoded;

        // Composer 1 wrote the list at the top level, Composer 2 writes it under
        // `packages`.
        return is_array($packages) ? array_values($packages) : null;
    }
}
