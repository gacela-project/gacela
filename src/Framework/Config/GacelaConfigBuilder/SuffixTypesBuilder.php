<?php

declare(strict_types=1);

namespace Gacela\Framework\Config\GacelaConfigBuilder;

use Gacela\Framework\ClassResolver\ResolvableTypes;
use Gacela\Framework\Exception\ResolvableTypeException;

use function array_unique;
use function array_values;
use function class_exists;
use function in_array;
use function interface_exists;

/**
 * The kinds this project resolves by suffix: the four pillars, and those
 * declared with {@see declareType()}.
 *
 * @psalm-type SuffixTypes = array<string, list<string>>
 */
final class SuffixTypesBuilder
{
    public const DEFAULT_SUFFIX_TYPES = ResolvableTypes::BUILT_IN;

    /** @var array<string, list<string>> */
    private array $suffixTypes = self::DEFAULT_SUFFIX_TYPES;

    public function addFacade(string $suffix): self
    {
        return $this->addType(ResolvableTypes::FACADE, $suffix);
    }

    public function addFactory(string $suffix): self
    {
        return $this->addType(ResolvableTypes::FACTORY, $suffix);
    }

    public function addConfig(string $suffix): self
    {
        return $this->addType(ResolvableTypes::CONFIG, $suffix);
    }

    public function addProvider(string $suffix): self
    {
        return $this->addType(ResolvableTypes::PROVIDER, $suffix);
    }

    /**
     * Teach one kind a further suffix. The kind may be a pillar or a declared one.
     */
    public function addType(string $kind, string $suffix): self
    {
        return $this->declareType($kind, null, [$suffix]);
    }

    /**
     * Declare a kind, or add suffixes to one that already exists. A suffix claimed
     * by another kind is refused here, or declaration order would decide which one
     * wins.
     *
     * The abstract class is only checked, so a typo fails at bootstrap.
     *
     * @param class-string|null $abstractClass
     * @param list<string> $suffixes
     */
    public function declareType(string $kind, ?string $abstractClass = null, array $suffixes = []): self
    {
        if ($kind === '') {
            throw ResolvableTypeException::emptyKind();
        }

        if ($abstractClass !== null && !class_exists($abstractClass) && !interface_exists($abstractClass, false)) {
            throw ResolvableTypeException::unknownAbstractClass($kind, $abstractClass);
        }

        $suffixes = $suffixes === [] ? [$kind] : $suffixes;

        foreach ($suffixes as $suffix) {
            $this->assertSuffixIsFree($kind, $suffix);
        }

        $this->suffixTypes[$kind] = array_values(array_unique([
            ...$this->suffixTypes[$kind] ?? [],
            ...$suffixes,
        ]));

        return $this;
    }

    /**
     * `declareType()` already stores a deduplicated list.
     *
     * @return SuffixTypes
     */
    public function build(): array
    {
        return $this->suffixTypes;
    }

    /**
     * {@see ResolvableTypes::matchOrder()} drops a suffix two kinds share, so a
     * class with it could not be resolved back to its kind. Pillars may share one.
     */
    private function assertSuffixIsFree(string $kind, string $suffix): void
    {
        foreach ($this->suffixTypes as $otherKind => $otherSuffixes) {
            if ($otherKind === $kind) {
                continue;
            }

            if (!in_array($suffix, $otherSuffixes, true)) {
                continue;
            }

            if (!isset(ResolvableTypes::BUILT_IN[$kind]) || !isset(ResolvableTypes::BUILT_IN[$otherKind])) {
                throw ResolvableTypeException::suffixAlreadyClaimed($suffix, $otherKind, $kind);
            }
        }
    }
}
