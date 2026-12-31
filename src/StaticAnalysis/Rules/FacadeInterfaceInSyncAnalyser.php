<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\Framework\AbstractFacade;
use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\ClassAnalyserInterface;
use Gacela\StaticAnalysis\ShortName;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Stmt\ClassLike;

use function sprintf;
use function str_starts_with;

/**
 * Reports public Facade methods missing from the Facade's own `*FacadeInterface`,
 * which consumers type-hinting the interface cannot reach. PHP already rejects the
 * opposite.
 *
 * Applies only when a facade implements the interface named after it (`FooFacade`
 * implements `FooFacadeInterface`).
 */
final class FacadeInterfaceInSyncAnalyser implements ClassAnalyserInterface
{
    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array
    {
        if (!$class->extendsClass(AbstractFacade::class)) {
            return [];
        }

        $facadeInterface = $this->matchingInterface($class);
        if ($facadeInterface === null) {
            return [];
        }

        $violations = [];

        foreach ($node->getMethods() as $method) {
            $methodName = $method->name->toString();
            if (!$method->isPublic()) {
                continue;
            }

            // `__construct` and friends are not part of the facade's surface.
            if (str_starts_with($methodName, '__')) {
                continue;
            }

            // A static method is not reached through an instance, and requiring it
            // would force every implementer to carry it.
            if ($method->isStatic()) {
                continue;
            }

            if ($class->interfaceHasMethod($facadeInterface, $methodName)) {
                continue;
            }

            $violations[] = new Violation(
                sprintf(
                    'Facade method %s::%s() is missing from %s. Consumers type-hinting the interface cannot reach it: declare it in the interface, or make the method non-public.',
                    $class->name(),
                    $methodName,
                    $facadeInterface,
                ),
                'gacela.facadeInterfaceDrift',
                sprintf('Declare it in %s, or make the method non-public.', $facadeInterface),
                $method,
            );
        }

        return $violations;
    }

    private function matchingInterface(AnalysedClassInterface $class): ?string
    {
        $expected = ShortName::of($class->name()) . 'Interface';

        foreach ($class->interfaceNames() as $interface) {
            if (ShortName::of($interface) === $expected) {
                return $interface;
            }
        }

        return null;
    }
}
