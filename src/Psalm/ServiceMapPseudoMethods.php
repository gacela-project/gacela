<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\StaticAnalysis\ResolvedName;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Storage\MethodStorage;
use Psalm\Type;

use function strtolower;

/**
 * Types `getFacade()`/`getFactory()`/`getConfig()` from the `#[ServiceMap]`
 * attribute, the way `ServiceMapMethodsClassReflectionExtension` does for PHPStan.
 *
 * A pseudo-method and not a return-type provider, because `__call` serves the
 * method and Psalm must first know that it is callable.
 */
final class ServiceMapPseudoMethods implements AfterClassLikeVisitInterface
{
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        $storage = $event->getStorage();

        foreach ($event->getStmt()->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                // toString() yields what the source wrote, such as "ServiceMap" for an
                // imported attribute. The resolver leaves the fully-qualified name on
                // the node.
                if (self::resolvedName($attribute->name) !== ServiceMap::class) {
                    continue;
                }

                $declared = self::readArguments($attribute->args);
                if ($declared === null) {
                    continue;
                }

                [$method, $className] = $declared;

                $pseudoMethod = new MethodStorage();
                $pseudoMethod->cased_name = $method;
                $pseudoMethod->is_static = false;
                $pseudoMethod->return_type = new Type\Union([new Type\Atomic\TNamedObject($className)]);

                $storage->pseudo_methods[strtolower($method)] = $pseudoMethod;
            }
        }
    }

    private static function resolvedName(Node $node): ?string
    {
        return $node instanceof Name ? ResolvedName::of($node) : null;
    }

    /**
     * @param array<array-key, \PhpParser\Node\Arg> $args
     *
     * @return array{string, string}|null
     */
    private static function readArguments(array $args): ?array
    {
        $method = null;
        $className = null;

        foreach ($args as $position => $arg) {
            $name = $arg->name?->toString() ?? (($position === 0) ? 'method' : 'className');

            if ($name === 'method' && $arg->value instanceof String_) {
                $method = $arg->value->value;
            }

            if ($name === 'className'
                && $arg->value instanceof ClassConstFetch
                && $arg->value->name instanceof Identifier
                && $arg->value->name->toLowerString() === 'class'
            ) {
                $className = self::resolvedName($arg->value->class);
            }
        }

        if ($method === null || $className === null) {
            return null;
        }

        return [$method, $className];
    }
}
