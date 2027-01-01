<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\Framework\AbstractFactory;
use Gacela\StaticAnalysis\LoadedClass;
use Gacela\StaticAnalysis\ProvidingMethod;
use Gacela\StaticAnalysis\ResolvedName;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Name;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_values;
use function count;

/**
 * Types `getProvidedDependency(Foo::class)` as `Foo`, the way
 * {@see \Gacela\PHPStan\Reflection\GetProvidedDependencyReturnTypeExtension} does
 * for PHPStan, and `getProvidedDependency(Provider::SOME_ID)` as what the `#[Provides]`
 * method of that id returns. A key written as a plain string still returns `mixed`.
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

        // Null rather than mixed leaves the declared return type in place, and lets
        // another plugin have a go at the same call.
        return self::providedType($event, $args[0]);
    }

    /**
     * Read through the inferred type, so a class-string held in a variable resolves
     * too. Every key the argument may hold counts, because the call can return any
     * of them, as in the PHPStan extension.
     */
    private static function providedType(MethodReturnTypeProviderEvent $event, Arg $arg): ?Union
    {
        $type = $event->getSource()->getNodeTypeProvider()->getType($arg->value);
        if (!$type instanceof Union) {
            return null;
        }

        $literals = $type->getLiteralStrings();
        if ($literals === [] || count($literals) !== count($type->getAtomicTypes())) {
            return null;
        }

        $declaredType = self::declaredByProvider($event, $arg, $literals);
        if ($declaredType instanceof Union) {
            return $declaredType;
        }

        $classes = [];
        foreach ($literals as $literal) {
            // Through the autoloader and not Psalm's codebase, so that this and the
            // PHPStan extension answer the same.
            if (!LoadedClass::exists($literal->value)) {
                return null;
            }

            $classes[] = new TNamedObject($literal->value);
        }

        return new Union($classes);
    }

    /**
     * @param array<array-key, TLiteralString> $ids
     */
    private static function declaredByProvider(MethodReturnTypeProviderEvent $event, Arg $arg, array $ids): ?Union
    {
        $key = $arg->value;
        $caller = $event->getSource()->getFQCLN();
        $id = array_values($ids)[0]->value;

        if (!$key instanceof ClassConstFetch
            || !$key->class instanceof Name
            || $caller === null
            || count($ids) !== 1
            || LoadedClass::exists($id)
        ) {
            return null;
        }

        $provider = ResolvedName::of($key->class);
        $method = ProvidingMethod::nameFor($caller, $provider, $id);

        if ($method === null) {
            return null;
        }

        $codebase = $event->getSource()->getCodebase();
        $methodId = $provider . '::' . $method;

        // Also tells Psalm's cache that this call depends on that method. Named
        // arguments, because Psalm 7 has them in another order.
        $exists = $codebase->methodExists(
            $methodId,
            code_location: $event->getCodeLocation(),
            calling_method_id: $event->getContext()->calling_method_id,
        );

        if (!$exists) {
            return null;
        }

        return $codebase->getMethodReturnType($methodId, $provider);
    }
}
