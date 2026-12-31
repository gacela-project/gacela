<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\PublicApiSurface;
use Psalm\Exception\ConfigException;
use SimpleXMLElement;

use function count;
use function ctype_digit;
use function filter_var;
use function in_array;
use function ltrim;
use function sprintf;
use function substr;
use function trim;

/**
 * Reads the plugin's own configuration element. A half-written one fails, so a
 * check never turns itself off.
 *
 * @internal
 */
final class PluginXml
{
    /**
     * Null when the element was not written, which leaves a check off.
     *
     * An absent child reads as an empty element and not as null, so the count says
     * whether one was written. It counts the matching siblings, so
     * `<crossModule rootNamespace="App"/>` counts one.
     */
    public static function element(?SimpleXMLElement $child): ?SimpleXMLElement
    {
        if (!$child instanceof SimpleXMLElement) {
            return null;
        }

        return count($child) === 0 ? null : $child;
    }

    /**
     * @throws ConfigException
     */
    public static function requiredAttribute(SimpleXMLElement $element, string $attribute, string $why): string
    {
        $value = trim((string)($element[$attribute] ?? ''));

        if ($value === '') {
            throw new ConfigException(sprintf('<%s> needs a %s: %s', $element->getName(), $attribute, $why));
        }

        return $value;
    }

    /**
     * @throws ConfigException
     */
    public static function modulePathSegments(SimpleXMLElement $element): int
    {
        if (!isset($element['modulePathSegments'])) {
            return 1;
        }

        $segments = trim((string)$element['modulePathSegments']);
        $depth = filter_var(ltrim($segments, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!ctype_digit($segments) || $depth === false) {
            throw new ConfigException(
                'modulePathSegments must be a positive number of namespace segments, got: ' . $segments,
            );
        }

        return $depth;
    }

    /**
     * @param list<string> $attributes
     * @param list<string> $children
     */
    public static function rejectUnknown(SimpleXMLElement $element, array $attributes, array $children): void
    {
        self::rejectUnknownAttributes($element, $attributes);
        self::rejectUnknownChildren($element, $children);
    }

    /**
     * @return list<string>
     */
    public static function sharedNamespaces(SimpleXMLElement $element): array
    {
        return self::childValues($element, 'sharedNamespace');
    }

    /**
     * Receivers a cross-module call may land on whatever module they belong to.
     *
     * @return list<string>
     */
    public static function ignoreReceivers(SimpleXMLElement $element): array
    {
        return self::childValues($element, 'ignoreReceiver');
    }

    /**
     * The sub-namespace names a module publishes, or the default when the project
     * writes none.
     *
     * A lone `<publicApiSegment/>` turns the convention off, so this asks whether an
     * element was written before reading the values: {@see childValues()} drops the
     * empty one.
     *
     * @return list<string>
     */
    public static function publicApiSegments(SimpleXMLElement $element): array
    {
        if (!self::element($element->publicApiSegment) instanceof SimpleXMLElement) {
            return PublicApiSurface::DEFAULT_SEGMENTS;
        }

        return self::childValues($element, 'publicApiSegment');
    }

    /**
     * @param list<string> $allowed
     */
    private static function rejectUnknownAttributes(SimpleXMLElement $element, array $allowed): void
    {
        foreach ($element->attributes() ?? [] as $name => $attribute) {
            if (!in_array($name, $allowed, true)) {
                throw new ConfigException(sprintf('<%s> does not take attribute "%s".', $element->getName(), $name));
            }
        }
    }

    /**
     * @param list<string> $allowed
     */
    private static function rejectUnknownChildren(SimpleXMLElement $element, array $allowed): void
    {
        /** @var iterable<SimpleXMLElement> $children */
        $children = $element->children() ?? [];
        foreach ($children as $child) {
            $name = $child->getName();
            if (in_array($name, $allowed, true)) {
                continue;
            }

            $singular = substr($name, 0, -1);
            $hint = in_array($singular, $allowed, true) && $name === $singular . 's'
                ? sprintf('; did you mean <%s>?', $singular)
                : '.';
            throw new ConfigException(sprintf('<%s> does not take <%s>%s', $element->getName(), $name, $hint));
        }
    }

    /**
     * Every non-empty `<$child>` under the element, trimmed.
     *
     * @return list<string>
     */
    private static function childValues(SimpleXMLElement $element, string $child): array
    {
        $values = [];

        /** @var iterable<SimpleXMLElement> $nodes reading a child by name yields the elements with it */
        $nodes = $element->{$child};

        foreach ($nodes as $node) {
            $value = trim((string)$node);
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }
}
