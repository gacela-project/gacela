<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver;

use Gacela\Framework\Exception\ResolvableTypeException;

use function array_keys;
use function count;
use function krsort;
use function strlen;

/**
 * Every class kind Gacela resolves by suffix, and the suffixes each answers to:
 * the four pillars and what the project declares.
 *
 * Static, because `ResolvableType::fromClassName()` is static and runs where
 * no container is available. {@see syncFrom()} fills it once per bootstrap.
 *
 * @internal
 */
final class ResolvableTypes
{
    public const FACADE = 'Facade';

    public const FACTORY = 'Factory';

    public const CONFIG = 'Config';

    public const PROVIDER = 'Provider';

    /** The four kinds that always exist, and the suffix each answers to by default. */
    public const BUILT_IN = [
        self::FACADE => [self::FACADE],
        self::FACTORY => [self::FACTORY],
        self::CONFIG => [self::CONFIG],
        self::PROVIDER => [self::PROVIDER],
    ];

    /** @var array<string, list<string>> kind => suffixes, built-ins included */
    private static array $suffixes = self::BUILT_IN;

    /** @var array<string, string>|null memo of matchOrder(): suffix => kind */
    private static ?array $matchOrder = null;

    /**
     * Not called on a cache reset: declarations are configuration, and
     * {@see syncFrom()} replaces them. Going back to the pillars in between would
     * drop the key memos and normalize every class name again on each bootstrap.
     *
     * @internal
     */
    public static function resetToBuiltIn(): bool
    {
        return self::apply(self::BUILT_IN);
    }

    /**
     * Take the kinds the merged configuration declared. One source alone does not
     * know the kinds that another one declares.
     *
     * @param array<string, list<string>> $suffixes
     */
    public static function syncFrom(array $suffixes): bool
    {
        return self::apply($suffixes === [] ? self::BUILT_IN : $suffixes);
    }

    /**
     * Refuse a suffix that names more than one kind.
     *
     * Called for one source while it is declared, so the error points at the line
     * that wrote it, and again for the merge of every source.
     *
     * Pillars may share a suffix: only the lookup from suffix to kind gets less
     * exact.
     *
     * @param array<string, list<string>> $suffixesByKind
     */
    public static function assertUnambiguous(array $suffixesByKind): void
    {
        $owners = [];
        foreach ($suffixesByKind as $kind => $suffixes) {
            foreach ($suffixes as $suffix) {
                $owners[$suffix][] = $kind;
            }
        }

        foreach ($owners as $suffix => $claimants) {
            if (count($claimants) < 2) {
                continue;
            }

            foreach ($claimants as $claimant) {
                if (!isset(self::BUILT_IN[$claimant])) {
                    throw ResolvableTypeException::suffixAlreadyClaimed($suffix, $claimants[0], $claimant);
                }
            }
        }
    }

    /**
     * The kinds a project declared, without the four that always exist.
     *
     * @return list<string>
     */
    public static function declaredKinds(): array
    {
        $declared = [];

        foreach (array_keys(self::$suffixes) as $kind) {
            if (!isset(self::BUILT_IN[$kind])) {
                $declared[] = $kind;
            }
        }

        return $declared;
    }

    /**
     * Suffix to the kind it names, longest suffix first: a project's
     * `ServiceProvider` must win over the built-in `Provider` it ends with.
     *
     * @return array<string, string>
     */
    public static function matchOrder(): array
    {
        if (self::$matchOrder !== null) {
            return self::$matchOrder;
        }

        $owners = [];
        foreach (self::$suffixes as $kind => $suffixes) {
            foreach ($suffixes as $suffix) {
                $owners[$suffix][] = $kind;
            }
        }

        $byLength = [];
        foreach (self::$suffixes as $kind => $suffixes) {
            foreach ($suffixes as $suffix) {
                // A suffix two kinds share cannot say which one a class is, so the
                // caller falls back to the last namespace segment.
                if (count($owners[$suffix]) === 1) {
                    $byLength[strlen($suffix)][$suffix] = $kind;
                }
            }
        }

        krsort($byLength);

        $ordered = [];
        foreach ($byLength as $sameLength) {
            foreach ($sameLength as $suffix => $kind) {
                $ordered[$suffix] = $kind;
            }
        }

        return self::$matchOrder = $ordered;
    }

    /**
     * @param array<string, list<string>> $suffixes
     */
    private static function apply(array $suffixes): bool
    {
        // Most projects declare no kind of their own. Returning early keeps the
        // memoized match order, and costs less than writing the same values.
        if (self::$suffixes === $suffixes) {
            return false;
        }

        self::$suffixes = $suffixes;
        self::$matchOrder = null;

        return true;

    }
}
