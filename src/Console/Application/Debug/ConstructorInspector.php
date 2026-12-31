<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

use Gacela\Console\Domain\FileContent\PhpValue;

use Gacela\Container\Attribute\Inject;
use Gacela\Framework\ClassResolver\AbstractClassResolver;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use Gacela\Framework\Exception\GacelaNotBootstrappedException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;

use function class_exists;
use function interface_exists;
use function is_callable;
use function is_object;
use function sprintf;

/**
 * @psalm-import-type BindingsMap from GacelaConfigFileInterface
 */
final class ConstructorInspector
{
    /**
     * @param class-string $className
     */
    public function inspect(string $className): ConstructorInspection
    {
        $reflection = new ReflectionClass($className);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return new ConstructorInspection($className, false, []);
        }

        $bindings = $this->containerBindings();
        $parameters = [];

        foreach ($constructor->getParameters() as $parameter) {
            $parameters[] = $this->inspectParameter($parameter, $bindings);
        }

        return new ConstructorInspection($className, true, $parameters);
    }

    /**
     * @param BindingsMap $bindings
     */
    private function inspectParameter(ReflectionParameter $parameter, array $bindings): ParameterInspection
    {
        $type = $parameter->getType();
        $name = '$' . $parameter->getName();
        $renderedType = $this->renderType($type);

        $inject = $this->readInject($parameter);

        if (!$inject instanceof InjectedImplementation) {
            return $this->inspectByType($parameter, $type, $name, $renderedType, $bindings);
        }

        // `#[Inject(RedisCache::class)]` names what to inject, so that class
        // decides. The container reads the name only when it builds, so nothing
        // else reports a missing one.
        if ($inject->exists !== null) {
            return $inject->exists
                ? new ParameterInspection($name, $renderedType, ParameterStatus::Inject, $inject->detail)
                : new ParameterInspection($name, $renderedType, ParameterStatus::MissingType, $inject->detail);
        }

        // A bare `#[Inject]` resolves the parameter's own type, so it does not
        // prove that something can supply it.
        $inspection = $this->inspectByType($parameter, $type, $name, $renderedType, $bindings);

        return $inspection->isResolvable()
            ? new ParameterInspection($name, $renderedType, ParameterStatus::Inject, $inject->detail)
            : $inspection;
    }

    /**
     * @param BindingsMap $bindings
     */
    private function inspectByType(
        ReflectionParameter $parameter,
        ?ReflectionType $type,
        string $name,
        string $renderedType,
        array $bindings,
    ): ParameterInspection {
        if (!$type instanceof ReflectionType) {
            return $parameter->isDefaultValueAvailable()
                ? new ParameterInspection($name, $renderedType, ParameterStatus::HasDefault, $this->defaultDetail($parameter))
                : new ParameterInspection($name, $renderedType, ParameterStatus::NoTypeHint, 'no type hint and no default');
        }

        if (!$type instanceof ReflectionNamedType) {
            return new ParameterInspection($name, $renderedType, ParameterStatus::UnsupportedType, 'union/intersection types not inspected');
        }

        $typeName = $type->getName();

        if ($type->isBuiltin()) {
            if ($parameter->isDefaultValueAvailable()) {
                return new ParameterInspection($name, $renderedType, ParameterStatus::HasDefault, $this->defaultDetail($parameter));
            }

            return new ParameterInspection($name, $renderedType, ParameterStatus::ScalarWithoutDefault, 'scalar without default');
        }

        if (isset($bindings[$typeName])) {
            return new ParameterInspection(
                $name,
                $renderedType,
                ParameterStatus::Bound,
                sprintf('bound -> %s', $this->renderBindingTarget($bindings[$typeName])),
            );
        }

        if (class_exists($typeName)) {
            return new ParameterInspection($name, $renderedType, ParameterStatus::Autowirable, 'autowirable');
        }

        if (interface_exists($typeName, false)) {
            return new ParameterInspection($name, $renderedType, ParameterStatus::UnboundInterface, 'interface, no binding');
        }

        return new ParameterInspection($name, $renderedType, ParameterStatus::MissingType, 'type does not exist');
    }

    /**
     * ReflectionType::__toString() renders every shape as needed: `?Foo`, `mixed`,
     * `A|B` and `A&B`.
     */
    private function renderType(?ReflectionType $type): string
    {
        return $type instanceof ReflectionType
            ? (string) $type
            : 'mixed';
    }

    private function defaultDetail(ReflectionParameter $parameter): string
    {
        /** @var mixed $default */
        $default = $parameter->getDefaultValue();
        return sprintf('= %s', PhpValue::export($default));
    }

    /**
     * @param callable|class-string|object $target
     */
    private function renderBindingTarget(string|object|callable $target): string
    {
        if (is_object($target)) {
            return $target::class . ' instance';
        }

        if (is_callable($target)) {
            return 'callable';
        }

        return $target;
    }

    /**
     * The bindings of the container that builds the pillars. It can differ from the
     * application container, for example when a plugin registers on that one at
     * runtime, and then a pillar would be reported as buildable when it is not.
     *
     * @return BindingsMap
     */
    private function containerBindings(): array
    {
        try {
            return AbstractClassResolver::pillarContainer()->getBindings();
        } catch (GacelaNotBootstrappedException) {
            return [];
        }
    }

    /**
     * What `#[Inject]` says about this parameter, or null when it is absent.
     */
    private function readInject(ReflectionParameter $parameter): ?InjectedImplementation
    {
        // IS_INSTANCEOF, because the framework's `Inject` extends this one.
        $attributes = $parameter->getAttributes(Inject::class, ReflectionAttribute::IS_INSTANCEOF);
        if ($attributes === []) {
            return null;
        }

        $implementation = $attributes[0]->newInstance()->implementation;

        if ($implementation === null) {
            return new InjectedImplementation('inject', null);
        }

        return new InjectedImplementation(
            sprintf('inject -> %s', $implementation),
            class_exists($implementation),
        );
    }
}
