<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Reflection;

use Gacela\Framework\ServiceResolver\ServiceMapAccessors;
use PHPStan\Reflection\Annotations\AnnotationMethodReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\MethodsClassReflectionExtension;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\ObjectType;

use function array_key_exists;

/**
 * Types `getFacade()`/`getFactory()`/`getConfig()` from the `#[ServiceMap]`
 * attribute that declares them.
 *
 * It does not look at parents, because attributes do not inherit and the call would
 * fail at runtime.
 *
 * AnnotationMethodReflection is outside PHPStan's backward compatibility promise,
 * and so is implementing ExtendedMethodReflection. This one is safer: PHPStan
 * updates it whenever that interface grows.
 */
final class ServiceMapMethodsClassReflectionExtension implements MethodsClassReflectionExtension
{
    /** @var array<class-string, array<string, class-string|null>> */
    private array $mappedClasses = [];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
    ) {
    }

    public function hasMethod(ClassReflection $classReflection, string $methodName): bool
    {
        return $this->mappedClass($classReflection, $methodName) !== null;
    }

    public function getMethod(ClassReflection $classReflection, string $methodName): ExtendedMethodReflection
    {
        $mappedClass = $this->mappedClass($classReflection, $methodName);
        if ($mappedClass === null) {
            throw new ServiceMapMethodNotFoundException($classReflection->getName(), $methodName);
        }

        $returnType = new ObjectType($mappedClass);

        return new AnnotationMethodReflection(
            $methodName,
            $classReflection,
            $returnType,
            [],
            false,
            false,
            null,
            TemplateTypeMap::createEmpty(),
        );
    }

    /**
     * @return class-string|null
     */
    private function mappedClass(ClassReflection $classReflection, string $methodName): ?string
    {
        $className = $classReflection->getName();

        // PHPStan asks hasMethod() before getMethod(), so every typed accessor
        // is resolved at least twice.
        if (isset($this->mappedClasses[$className])
            && array_key_exists($methodName, $this->mappedClasses[$className])
        ) {
            return $this->mappedClasses[$className][$methodName];
        }

        return $this->mappedClasses[$className][$methodName]
            = $this->resolveMappedClass($classReflection, $methodName);
    }

    /**
     * @return class-string|null
     */
    private function resolveMappedClass(ClassReflection $classReflection, string $methodName): ?string
    {
        // Asking for the method would re-enter this extension and recurse;
        // the magic dispatch only exists if the class really has __call.
        if (!$classReflection->hasNativeMethod('__call')) {
            return null;
        }

        // Read natively: ClassReflection's own attribute accessor is newer than the
        // oldest `^2.0` PHPStan. The runtime uses the same query, so both agree.
        $className = ServiceMapAccessors::classNameFor($classReflection->getNativeReflection(), $methodName);

        if ($className === null) {
            return null;
        }

        // Asked of PHPStan and not the autoloader: it can type a class it scanned,
        // even when this process cannot load it.
        if (!$this->reflectionProvider->hasClass($className)) {
            return null;
        }

        return $className;
    }
}
