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
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use ReflectionClass;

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
 * of them mentions the accessor, or when the class calls a method by a computed name. A
 * call from outside the class is not seen: `__call()` is public.
 */
final class ServiceMapUnusedAnalyser implements ClassAnalyserInterface
{
    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array
    {
        $violations = [];

        foreach ($this->declaredAccessors($node) as $method => $attribute) {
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
     * @return array<string, Attribute> by method name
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
                        $accessors[$arg->value->value] = $attribute;
                    }
                }
            }
        }

        return $accessors;
    }

    private function mentions(ClassLike $node, string $method): bool
    {
        $mention = (new NodeFinder())->findFirst($node->stmts, static function (Node $inner) use ($method): bool {
            if ($inner instanceof MethodCall || $inner instanceof NullsafeMethodCall) {
                return !$inner->name instanceof Identifier || strcasecmp($inner->name->toString(), $method) === 0;
            }

            // A callable such as [$this, 'getFacade'].
            return $inner instanceof String_ && strcasecmp($inner->value, $method) === 0;
        });

        return $mention instanceof Node;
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
