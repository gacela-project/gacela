<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\Framework\AbstractFactory;
use Gacela\StaticAnalysis\LoadedClass;
use PhpParser\Node\Arg;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function count;

/**
 * Types `getProvidedDependency(Foo::class)` as `Foo`, the way
 * {@see \Gacela\PHPStan\Reflection\GetProvidedDependencyReturnTypeExtension} does
 * for PHPStan. A string key (`'some.service'`) still returns `mixed`.
 */
final class ProvidedDependencyReturnType implements MethodReturnTypeProviderInterface
{
    private const METHOD = 'getprovideddependency';

    public static function getClassLikeNames(): array
    {
        return [AbstractFactory::class];
    }

    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        if ($event->getMethodNameLowercase() !== self::METHOD || $event->getStmt()->isFirstClassCallable()) {
            return null;
        }

        $args = $event->getCallArgs();
        if (count($args) !== 1) {
            return null;
        }

        $className = self::resolvableClassName($event, $args[0]);

        // Returning null rather than mixed leaves the declared return type in
        // place, and lets another plugin have a go at the same call.
        if ($className === null) {
            return null;
        }

        return new Union([new TNamedObject($className)]);
    }

    /**
     * Read through the inferred type, so a class-string held in a variable resolves
     * too. A union answers with the first string that names a class, as in the PHPStan
     * extension.
     */
    private static function resolvableClassName(MethodReturnTypeProviderEvent $event, Arg $arg): ?string
    {
        $type = $event->getSource()->getNodeTypeProvider()->getType($arg->value);
        if (!$type instanceof Union) {
            return null;
        }

        foreach ($type->getLiteralStrings() as $literal) {
            // Through the autoloader and not Psalm's codebase, so that this and the
            // PHPStan extension answer the same.
            if (LoadedClass::exists($literal->value)) {
                return $literal->value;
            }
        }

        return null;
    }
}
