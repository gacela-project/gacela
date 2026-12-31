<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\PublicApi;

use Gacela\Console\Domain\FileContent\PhpValue;
use Gacela\Framework\AbstractFacade;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionType;

use function array_map;
use function dirname;
use function implode;
use function sprintf;
use function str_starts_with;

/**
 * What other modules can call on a Facade, as signatures.
 *
 * @internal
 */
final class FacadeMethods
{
    /**
     * In the order the Facade declares them.
     *
     * @param class-string $facadeClass
     *
     * @return list<string>
     */
    public static function signaturesOf(string $facadeClass): array
    {
        $signatures = [];
        foreach ((new ReflectionClass($facadeClass))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!str_starts_with($method->getName(), '__') && !self::isWrittenByGacela($method)) {
                $signatures[] = self::signatureOf($method);
            }
        }

        return $signatures;
    }

    /**
     * By file, because a method that comes from a trait names the Facade as its class.
     */
    private static function isWrittenByGacela(ReflectionMethod $method): bool
    {
        $framework = dirname((string) (new ReflectionClass(AbstractFacade::class))->getFileName());

        return str_starts_with((string) $method->getFileName(), $framework . DIRECTORY_SEPARATOR);
    }

    private static function signatureOf(ReflectionMethod $method): string
    {
        $returnType = self::typeOf($method->getReturnType());

        return sprintf(
            $returnType === '' ? '%s%s(%s)' : '%s%s(%s): %s',
            $method->isStatic() ? 'static ' : '',
            $method->getName(),
            implode(', ', array_map(self::parameter(...), $method->getParameters())),
            $returnType,
        );
    }

    private static function parameter(ReflectionParameter $parameter): string
    {
        $type = self::typeOf($parameter->getType());

        return sprintf(
            '%s%s%s$%s%s',
            $type === '' ? '' : $type . ' ',
            $parameter->isPassedByReference() ? '&' : '',
            $parameter->isVariadic() ? '...' : '',
            $parameter->getName(),
            $parameter->isDefaultValueAvailable() ? ' = ' . self::defaultOf($parameter) : '',
        );
    }

    private static function typeOf(?ReflectionType $type): string
    {
        return $type instanceof ReflectionType ? (string) $type : '';
    }

    private static function defaultOf(ReflectionParameter $parameter): string
    {
        $constant = $parameter->isDefaultValueConstant() ? $parameter->getDefaultValueConstantName() : null;

        return $constant ?? PhpValue::export($parameter->getDefaultValue());
    }
}
