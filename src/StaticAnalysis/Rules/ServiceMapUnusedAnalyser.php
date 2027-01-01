<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\ClassAnalyserInterface;
use Gacela\StaticAnalysis\LoadedClass;
use Gacela\StaticAnalysis\ResolvedName;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use ReflectionClass;

use function count;
use function file_get_contents;
use function is_file;
use function sprintf;
use function strcasecmp;
use function stripos;

/**
 * A `#[ServiceMap]` accessor that the class never calls.
 *
 * ```php
 *
 * #[ServiceMap(method: 'getConfig', className: WalletConfig::class)]
 * final class WalletCommand { use ServiceResolverAwareTrait; } // no getConfig() anywhere
 * ```
 *
 * The call can be out of sight, in a parent or a trait. The rule says nothing when one
 * of them mentions the accessor, or when the class could call it in a way that cannot be
 * read: a computed name, or an included file. A call from outside the class is not seen:
 * `__call()` is public.
 */
final class ServiceMapUnusedAnalyser implements ClassAnalyserInterface
{
    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array
    {
        $violations = [];

        foreach ($this->declaredAccessors($node) as [$method, $attribute]) {
            if ($this->mentions($node, $method)) {
                continue;
            }

            if ($this->inheritedCodeMentions($class->name(), $method)) {
                continue;
            }

            $violations[] = new Violation(
                sprintf('%s declares %s() with #[ServiceMap] and never calls it', $class->name(), $method),
                'gacela.serviceMapUnused',
                'Remove the attribute.',
                $attribute,
            );
        }

        return $violations;
    }

    /**
     * Only a name written as a string. Any other form is left alone.
     *
     * @return list<array{string, Attribute}> method name and its attribute
     */
    private function declaredAccessors(ClassLike $node): array
    {
        $accessors = [];

        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (strcasecmp(ResolvedName::of($attribute->name), ServiceMap::class) !== 0) {
                    continue;
                }

                foreach ($attribute->args as $position => $arg) {
                    $name = $arg->name?->toString() ?? ($position === 0 ? 'method' : '');

                    if ($name === 'method' && $arg->value instanceof String_) {
                        $accessors[] = [$arg->value->value, $attribute];
                    }
                }
            }
        }

        return $accessors;
    }

    private function mentions(ClassLike $node, string $method): bool
    {
        $mention = (new NodeFinder())->findFirst(
            $node->stmts,
            fn (Node $inner): bool => $this->mayCall($inner, $method),
        );

        return $mention instanceof Node;
    }

    private function mayCall(Node $node, string $method): bool
    {
        // `self::getFacade()` reaches `__call()` too, when there is an object.
        if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
            return !$node->name instanceof Identifier
                || strcasecmp($node->name->toString(), $method) === 0
                || strcasecmp($node->name->toString(), '__call') === 0;
        }

        // A callable such as [$this, $name].
        if ($node instanceof Array_) {
            return $this->isCallableWithComputedName($node);
        }

        // An included template has the same $this.
        return $node instanceof Include_
            || ($node instanceof String_ && strcasecmp($node->value, $method) === 0);
    }

    private function isCallableWithComputedName(Array_ $array): bool
    {
        $object = $array->items[0] ?? null;
        $name = $array->items[1] ?? null;

        if (count($array->items) !== 2 || !$object instanceof ArrayItem || !$name instanceof ArrayItem) {
            return false;
        }

        return $object->value instanceof Variable
            && $object->value->name === 'this'
            && !$name->value instanceof String_;
    }

    private function inheritedCodeMentions(string $className, string $method): bool
    {
        if (!LoadedClass::exists($className)) {
            return true;
        }

        foreach ($this->inheritedCode(new ReflectionClass($className)) as $source) {
            $file = $source->getFileName();

            // No file means a class of PHP itself.
            if ($file !== false && is_file($file) && stripos((string)file_get_contents($file), $method) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>> its parents, and the traits of all of them
     */
    private function inheritedCode(ReflectionClass $class): array
    {
        $sources = [];
        $parent = $class->getParentClass();

        if ($parent !== false) {
            $sources = [$parent, ...$this->inheritedCode($parent)];
        }

        foreach ($class->getTraits() as $trait) {
            if ($trait->getName() !== ServiceResolverAwareTrait::class) {
                $sources = [...$sources, $trait, ...$this->inheritedCode($trait)];
            }
        }

        return $sources;
    }
}
