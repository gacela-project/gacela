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
 * The one reader of `vendor/composer/installed.json`.
 *
 * Two things read that file -- package discovery at bootstrap, and the `doctor`
 * check that reports on what packages declared -- and a second parser of the
 * same file is how the two drift apart. It lives below the console because
 * discovery runs during `Gacela::bootstrap()`, where nothing of the console is
 * loaded.
 *
 * Absent, unreadable and malformed all collapse to null on purpose: this is a
 * manifest nobody here owns, and for every caller the three are the same
 * outcome -- there is nothing to read, so nothing is discovered.
 *
 * `installed.json` rather than `composer.lock`: the lock file says what should
 * be installed, and this one says what is, which is what `--no-dev` leaves
 * behind and what the running application actually has on disk.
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
     * The same, or an empty list when no package has the key anywhere.
     *
     * To decode the manifest of a real project takes over a millisecond, and
     * without a file cache every bootstrap asks. To look for the key first
     * takes a tenth of that, and most projects install no package with it.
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
     * What the file is right now, cheap enough to ask on every boot.
     *
     * Size and modification time, not a hash of the contents: hashing means
     * reading the whole file, and not reading it is the entire purpose of the
     * cache this keys. A `composer install` rewrites the file, so both halves
     * move together in practice -- but a reinstall of the same package set
     * leaves the size alone, and swapping one package for another of the same
     * name length leaves nothing but the size to notice.
     *
     * Null when there is no file, which is the same answer `read()` gives: a
     * caller that gets null here has nothing to key a cache on and nothing to
     * discover either.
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

        // Keys dropped rather than preserved: every caller iterates, and
        // Composer 1 wrote the list at the top level where Composer 2 writes it
        // under `packages`.
        return is_array($packages) ? array_values($packages) : null;
    }
}
