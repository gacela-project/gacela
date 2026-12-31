<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\CommandArguments;

use Gacela\Console\ConsoleConfig;
use Gacela\Console\Domain\ComposerAutoload\Psr4Directory;
use InvalidArgumentException;

use function count;

/**
 * @psalm-import-type ComposerJsonContent from ConsoleConfig
 */
final class CommandArgumentsParser implements CommandArgumentsParserInterface
{
    /**
     * @param ComposerJsonContent $composerJson
     */
    public function __construct(
        private array $composerJson,
    ) {
    }

    /**
     * @param string $desiredNamespace The location of the new module. For example: App/TestModule
     *
     * @throws InvalidArgumentException
     */
    public function parse(string $desiredNamespace): CommandArguments
    {
        // `App\Blog` is how PHP writes the name; the lookup below walks `/`.
        $desiredNamespace = trim(str_replace('\\', '/', $desiredNamespace), '/');

        $psr4 = $this->composerJson['autoload']['psr-4'] ?? [];
        $psr4Dev = $this->composerJson['autoload-dev']['psr-4'] ?? [];

        // `+` keeps the left operand, so autoload wins over autoload-dev.
        $psr4All = $psr4 + $psr4Dev;

        if ($psr4All === []) {
            throw CommandArgumentsException::noPsr4Mapping($desiredNamespace);
        }

        foreach ($this->allPossiblePsr4Combinations($desiredNamespace) as $psr4Combination) {
            $psr4Key = $psr4Combination . '\\';

            if (isset($psr4All[$psr4Key])) {
                return $this->foundPsr4($psr4Key, $psr4All[$psr4Key], $desiredNamespace);
            }
        }

        if (isset($psr4All[''])) {
            return $this->foundPsr4('', $psr4All[''], $desiredNamespace);
        }

        // Every prefix searched above, `autoload-dev` included, so the reader can
        // compare their typo against it.
        throw CommandArgumentsException::noAutoloadPsr4MatchFound($desiredNamespace, array_keys($psr4All));
    }

    /**
     * Every psr-4 prefix the requested namespace could match, longest first, so the
     * most specific mapping wins. `App/TestModule/TestSubModule` produces
     * [
     *   'App\TestModule\TestSubModule',
     *   'App\TestModule',
     *   'App',
     * ]
     *
     * @return list<string>
     */
    private function allPossiblePsr4Combinations(string $desiredNamespace): array
    {
        $result = [];

        foreach (explode('/', $desiredNamespace) as $explodedArg) {
            if ($result === []) {
                $result[] = $explodedArg;
            } else {
                $prevValue = $result[count($result) - 1];
                $result[] = $prevValue . '\\' . $explodedArg;
            }
        }

        return array_reverse($result);
    }

    /**
     * @param string|list<string> $psr4Value
     */
    private function foundPsr4(string $psr4Key, string|array $psr4Value, string $desiredNamespace): CommandArguments
    {
        $rootNamespace = rtrim($psr4Key, '\\');
        $rootDir = rtrim(Psr4Directory::firstOf($psr4Value), '/');

        // Only the matched prefix is removed: replacing it everywhere would turn
        // `App/Application` for `App\ => src/` into `src/srclication`.
        $prefixAsPath = str_replace('\\', '/', $rootNamespace);
        $remainder = trim(mb_substr($desiredNamespace, mb_strlen($prefixAsPath)), '/');

        return new CommandArguments(
            $this->join('\\', $rootNamespace, str_replace('/', '\\', $remainder)),
            $this->join('/', $rootDir, $remainder),
        );
    }

    /**
     * Joins the parts that are present, so a namespace root with nothing after
     * it does not pick up a dangling separator.
     */
    private function join(string $separator, string ...$parts): string
    {
        return implode($separator, array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
