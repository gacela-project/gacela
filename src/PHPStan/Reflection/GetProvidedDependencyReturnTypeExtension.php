<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Reflection;

use Gacela\Framework\AbstractFactory;
use Gacela\StaticAnalysis\LoadedClass;
use Gacela\StaticAnalysis\ProvidingMethod;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;

/**
 * Types `getProvidedDependency(Foo::class)` as `Foo`, when that class or interface
 * can be loaded, and `getProvidedDependency(Provider::SOME_ID)` as what the
 * `#[Provides]` method of that id returns. A key written as a plain string still
 * returns `mixed`: nothing would tell PHPStan to check the call again when the
 * Provider changes.
 */
final class GetProvidedDependencyReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
    ) {
    }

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

        $declaredType = $this->declaredByProvider($args[0]->value, $constantStrings, $scope);
        if ($declaredType instanceof Type) {
            return $declaredType;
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

    /**
     * @param list<ConstantStringType> $ids
     */
    private function declaredByProvider(Expr $key, array $ids, Scope $scope): ?Type
    {
        $caller = $scope->getClassReflection();

        if (!$key instanceof ClassConstFetch
            || !$key->class instanceof Name
            || !$caller instanceof ClassReflection
            || count($ids) !== 1
            || LoadedClass::exists($ids[0]->getValue())
        ) {
            return null;
        }

        $provider = $scope->resolveName($key->class);
        $method = ProvidingMethod::nameFor($caller->getName(), $provider, $ids[0]->getValue());

        if ($method === null) {
            return null;
        }

        if (!$this->reflectionProvider->hasClass($provider)) {
            return null;
        }

        return $this->reflectionProvider->getClass($provider)
            ->getMethod($method, $scope)
            ->getVariants()[0]
            ->getReturnType();
    }
}
