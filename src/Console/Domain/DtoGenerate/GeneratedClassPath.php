<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\DtoGenerate;

use Gacela\Console\Domain\PackageManifest\Psr4Prefixes;

use function str_replace;
use function strlen;
use function substr;
use function trim;

/**
 * Where a generated class file belongs, according to the project's own composer
 * `autoload`. The class then loads without an extra autoloader, and static
 * analysis can read it.
 */
final class GeneratedClassPath
{
    /**
     * @param array<string, string> $psr4Prefixes prefix => directory, relative to the root
     */
    public function __construct(
        private readonly array $psr4Prefixes,
        private readonly string $rootDir,
    ) {
    }

    /**
     * Null when no autoload prefix covers the class: the project has to say
     * where that namespace lives before anything can be written for it.
     */
    public function fileFor(string $className): ?string
    {
        // Longest prefix wins, the way composer resolves it: a project with both
        // `App\` and `App\Generated\` means the second for a class under it.
        $prefix = Psr4Prefixes::longestMatching($this->psr4Prefixes, $className);

        if ($prefix === null || $this->psr4Prefixes[$prefix] === '') {
            return null;
        }

        $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($className, strlen($prefix)));

        return $this->rootDir
            . DIRECTORY_SEPARATOR . $this->normalized($this->psr4Prefixes[$prefix])
            . DIRECTORY_SEPARATOR . $relative . '.php';
    }

    /**
     * Composer writes directories with forward slashes on every platform, so
     * `build/dto` has to be translated on windows.
     */
    private function normalized(string $directory): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, trim($directory, '/\\'));
    }
}
