<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\ClassAnalyserInterface;
use Gacela\StaticAnalysis\ResolvedName;
use Gacela\StaticAnalysis\ShortName;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\TraitUse;

use function array_filter;
use function array_keys;
use function in_array;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function sprintf;

use function strcasecmp;
use function strtolower;

use const PREG_SET_ORDER;

/**
 * A pillar accessor documented with `@method` and not declared with `#[ServiceMap]`.
 * Resolving it from the docblock or the `use` statements is deprecated and removed in
 * 3.0.
 *
 * ```php
 *
 * /** @method WalletFacade getFacade() *\/
 * final class WalletCommand { use ServiceResolverAwareTrait; }
 * ```
 *
 * The runtime notice only covers accessors a run reaches with a cold cache. This
 * covers every class.
 *
 * It runs in a consumer's build, so it only reports:
 *
 * - classes using {@see ServiceResolverAwareTrait} directly, because a parent's use
 *   is not visible in one file;
 * - a `@method` naming a method the class does not declare, because a real one never
 *   reaches `__call()`;
 * - not `@extends AbstractFacade<X>`, which only adds a type.
 */
final class ServiceMapMissingAnalyser implements ClassAnalyserInterface
{
    /** One class name, optionally qualified, and nothing else. */
    private const CLASS_NAME = '#^\\\\?[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*(?:\\\\[A-Za-z_\\x80-\\xff][A-Za-z0-9_\\x80-\\xff]*)*$#';

    /**
     * Names the pattern above accepts that still are not a class to declare.
     * `self::class` would resolve to the caller, not to what it returns.
     */
    private const NOT_A_CLASS = [
        'self', 'static', 'parent', 'string', 'int', 'float', 'bool', 'array',
        'object', 'mixed', 'callable', 'iterable', 'void', 'never', 'null', 'false', 'true',
    ];

    /**
     * `@method [static] <type> <name>`. A tag without a return type does not match,
     * because nothing can be suggested for it. The parameter list is optional, as in
     * `DocBlockParser`.
     */
    private const METHOD_TAG = '#^[ \t]*(?:/?\*+[ \t]*)?@method\s+(?:static\s+)?(?P<type>[^\s(]+)\s+(?P<name>\w+)#m';

    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array
    {
        $violations = [];

        foreach ($this->missingAccessors($node) as $method => $type) {
            $violations[] = new Violation(
                sprintf(
                    '%s::%s() is resolved from its @method docblock, which is deprecated and removed in 3.0',
                    $class->name(),
                    $method,
                ),
                'gacela.serviceMapMissing',
                sprintf(
                    "Declare it with #[ServiceMap(method: '%s', className: %s::class)].",
                    $method,
                    $type,
                ),
            );
        }

        return $violations;
    }

    /**
     * The accessors this class resolves from its docblock, each with the type to declare
     * it as. Public because `migrate:service-map` writes the attribute for them.
     *
     * @return array<string, string> method name => type as written
     */
    public function missingAccessors(ClassLike $node): array
    {
        if (!$this->usesTheResolverTrait($node)) {
            return [];
        }

        $docBlock = $node->getDocComment()?->getText() ?? '';

        $documented = $this->accessorsDocumented($docBlock);
        $declared = $this->accessorsDeclaredByAttribute($node, $documented);
        $missing = [];

        foreach ($documented as $method => $type) {
            if (in_array($method, $declared, true)) {
                continue;
            }

            if ($node->getMethod($method) instanceof ClassMethod) {
                continue;
            }

            // `A|B::class` is valid PHP, so it would only fail when the
            // attribute is read.
            if (!$this->isDeclarableType($type)) {
                continue;
            }

            $missing[$method] = $type;
        }

        return $missing;
    }

    /**
     * A single class name, qualified or not. `::class` on a union, a nullable, a scalar
     * or `self` is meaningless or names another class.
     */
    private function isDeclarableType(string $type): bool
    {
        if (preg_match(self::CLASS_NAME, $type) !== 1) {
            return false;
        }

        return !in_array(strtolower(ltrim($type, '\\')), self::NOT_A_CLASS, true);
    }

    private function usesTheResolverTrait(ClassLike $node): bool
    {
        foreach ($node->stmts as $statement) {
            if (!$statement instanceof TraitUse) {
                continue;
            }

            foreach ($statement->traits as $trait) {
                if (ResolvedName::of($trait) === ServiceResolverAwareTrait::class) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The type is reported as the docblock spells it, because the suggested attribute goes
     * into the same file, with the same imports.
     *
     * @return array<string, string> method name => type as written
     */
    private function accessorsDocumented(string $docBlock): array
    {
        preg_match_all(self::METHOD_TAG, $docBlock, $matches, PREG_SET_ORDER);

        $accessors = [];

        foreach ($matches as $match) {
            $accessors[$match['name']] = $match['type'];
        }

        return $accessors;
    }

    /**
     * Attributes are read off this class only, because PHP does not inherit them.
     *
     * @param array<string, string> $documented method name => type as written
     *
     * @return list<string>
     */
    private function accessorsDeclaredByAttribute(ClassLike $node, array $documented): array
    {
        $declared = [];

        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                // The resolved name, not the short one: another `ServiceMap` declares
                // nothing the runtime reads.
                if (strcasecmp(ResolvedName::of($attribute->name), ServiceMap::class) !== 0) {
                    continue;
                }

                $argument = $this->argument($attribute->args, 'method', 0);
                if (!$argument instanceof Expr) {
                    continue;
                }

                $method = $this->stringValue($argument, $node);
                $declared = $method !== null
                    ? [...$declared, $method]
                    : [...$declared, ...$this->accessorsThatCouldBe($attribute->args, $documented)];
            }
        }

        return $declared;
    }

    /**
     * An attribute can write the name in a way this does not read, such as a constant of
     * an interface. It then declares one of the accessors that return its class, or any of
     * them when none does. Declaring one twice is worse than not reporting it.
     *
     * @param list<Arg>             $args
     * @param array<string, string> $documented method name => type as written
     *
     * @return list<string>
     */
    private function accessorsThatCouldBe(array $args, array $documented): array
    {
        $className = $this->argument($args, 'className', 1);
        if (!$className instanceof ClassConstFetch || !$className->class instanceof Name) {
            return array_keys($documented);
        }

        $shortName = ShortName::of(ResolvedName::of($className->class));
        $sameType = array_filter(
            $documented,
            static fn (string $type): bool => strcasecmp(ShortName::of($type), $shortName) === 0,
        );

        return array_keys($sameType === [] ? $documented : $sameType);
    }

    /**
     * Both spellings reach an argument: `#[ServiceMap('getFacade', X::class)]`
     * and `#[ServiceMap(method: 'getFacade', className: X::class)]`.
     *
     * @param list<Arg> $args
     */
    private function argument(array $args, string $name, int $index): ?Expr
    {
        foreach ($args as $position => $arg) {
            // Named, any argument may say so. Unnamed, only its position tells.
            $isWanted = $arg->name instanceof Identifier
                ? $arg->name->toString() === $name
                : $position === $index;

            if ($isWanted) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * A literal, or a constant of this class that holds one:
     * `method: self::ACCESSOR`.
     */
    private function stringValue(Expr $value, ClassLike $node): ?string
    {
        if ($value instanceof String_) {
            return $value->value;
        }

        if (!$value instanceof ClassConstFetch
            || !$value->class instanceof Name
            || !$value->name instanceof Identifier
            || !$this->names($value->class, $node)
        ) {
            return null;
        }

        foreach ($node->getConstants() as $constants) {
            foreach ($constants->consts as $constant) {
                if ($constant->name->toString() === $value->name->toString() && $constant->value instanceof String_) {
                    return $constant->value->value;
                }
            }
        }

        return null;
    }

    private function names(Name $name, ClassLike $node): bool
    {
        if (in_array(strtolower($name->toString()), ['self', 'static'], true)) {
            return true;
        }

        // php-parser fills the property. Psalm's own resolver leaves it unset,
        // where a plain read is an error, and writes the attribute.
        return $this->isSameClass($name, $node->namespacedName ?? $node->getAttribute('namespacedName'));
    }

    private function isSameClass(Name $name, mixed $own): bool
    {
        return $own instanceof Name && strcasecmp(ResolvedName::of($name), $own->toString()) === 0;
    }
}
