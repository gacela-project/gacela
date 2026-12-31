<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Reflection;

use Gacela\Framework\AbstractFactory;
use Gacela\StaticAnalysis\LoadedClass;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;

/**
 * Types `getProvidedDependency(Foo::class)` as `Foo`, when that class or interface
 * can be loaded. A string key (`'some.service'`) still returns `mixed`, because
 * nothing says what it resolves to.
 */
final class GetProvidedDependencyReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return AbstractFactory::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'getProvidedDependency';
    }

    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        Scope $scope,
    ): ?Type {
        if ($methodCall->isFirstClassCallable()) {
            return null;
        }

        $args = $methodCall->getArgs();
        if (count($args) !== 1) {
            return null;
        }

        $constantStrings = $scope->getType($args[0]->value)->getConstantStrings();
        if ($constantStrings === []) {
            return null;
        }

        // Every key the argument may hold, because the call can return any of
        // them.
        $types = [];
        foreach ($constantStrings as $constantString) {
            $className = $constantString->getValue();

            if (!LoadedClass::exists($className)) {
                return null;
            }

            $types[] = new ObjectType($className);
        }

        return TypeCombinator::union(...$types);
    }
}
