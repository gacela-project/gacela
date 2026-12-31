<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\ModuleRules;

use JsonException;

use function array_key_exists;
use function array_values;
use function file_get_contents;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * The dependencies between modules a team decided on. The same file feeds
 * `debug:graph --check`, the PHPStan and Psalm rules, and
 * {@see \Gacela\Console\Testing\ModuleAssertions}.
 */
final class ModuleRuleSet
{
    /**
     * @param list<ModuleRule> $rules
     */
    private function __construct(
        private readonly array $rules,
    ) {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @throws MalformedModuleRulesException
     */
    public static function fromFile(string $path): self
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw MalformedModuleRulesException::unreadableFile($path);
        }

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw MalformedModuleRulesException::invalidJson($path, $jsonException->getMessage(), $jsonException);
        }

        if (!is_array($decoded)) {
            throw MalformedModuleRulesException::missingRulesList();
        }

        return self::fromDecodedJson($decoded);
    }

    /**
     * @param array<mixed> $decoded
     *
     * @throws MalformedModuleRulesException
     */
    public static function fromDecodedJson(array $decoded): self
    {
        $entries = $decoded['rules'] ?? null;
        if (!is_array($entries)) {
            throw MalformedModuleRulesException::missingRulesList();
        }

        $rules = [];
        $position = 0;

        /** @var mixed $entry */
        foreach ($entries as $entry) {
            $rules[] = self::ruleFrom($entry, $position);
            ++$position;
        }

        return new self($rules);
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }

    /**
     * The first rule that governs `$fromModule` and forbids `$toModule`, as a finding,
     * or null when no rule forbids it.
     */
    public function violationFor(string $fromModule, string $toModule): ?ModuleRuleViolation
    {
        foreach ($this->rules as $rule) {
            if ($rule->governs($fromModule) && $rule->forbids($toModule)) {
                return new ModuleRuleViolation($fromModule, $toModule, $rule->reason);
            }
        }

        return null;
    }

    /**
     * Every namespace the file names, in order, so a caller can report one that matches
     * no module any more.
     *
     * @return list<string>
     */
    public function declaredNamespaces(): array
    {
        $namespaces = [];

        foreach ($this->rules as $rule) {
            foreach ($rule->namespaces() as $namespace) {
                $namespaces[$namespace] = $namespace;
            }
        }

        return array_values($namespaces);
    }

    private static function ruleFrom(mixed $entry, int $position): ModuleRule
    {
        if (!is_array($entry)) {
            throw MalformedModuleRulesException::entryIsNotAnObject($position);
        }

        $from = $entry['from'] ?? null;
        if (!is_string($from) || trim($from, '\\') === '') {
            throw MalformedModuleRulesException::missingFrom($position);
        }

        $from = trim($from, '\\');

        $hasAllow = array_key_exists('allow', $entry);
        $hasDeny = array_key_exists('deny', $entry);
        if ($hasAllow && $hasDeny) {
            throw MalformedModuleRulesException::bothDirections($position);
        }

        if (!$hasAllow && !$hasDeny) {
            throw MalformedModuleRulesException::missingDirection($position);
        }

        $reason = $entry['reason'] ?? null;
        if (!is_string($reason) || $reason === '') {
            throw MalformedModuleRulesException::missingReason($position);
        }

        if ($hasDeny) {
            $deny = self::namespaceList($entry['deny'], $position);
            if ($deny === []) {
                throw MalformedModuleRulesException::emptyDeny($position);
            }

            return ModuleRule::deny($from, $deny, $reason);
        }

        return ModuleRule::allow($from, self::namespaceList($entry['allow'], $position), $reason);
    }

    /**
     * @return list<string>
     */
    private static function namespaceList(mixed $value, int $position): array
    {
        if (!is_array($value)) {
            throw MalformedModuleRulesException::missingDirection($position);
        }

        $namespaces = [];

        /** @var mixed $item */
        foreach ($value as $item) {
            if (!is_string($item) || trim($item, '\\') === '') {
                throw MalformedModuleRulesException::nonStringNamespace($position);
            }

            $namespaces[] = trim($item, '\\');
        }

        return $namespaces;
    }
}
