<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\Framework\AbstractFacade;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\ClassResolver\ResolvableTypes;
use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\ClassAnalyserInterface;
use Gacela\StaticAnalysis\FacadeSurface;
use Gacela\StaticAnalysis\ResolvedName;
use Gacela\StaticAnalysis\ShortName;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;

use function array_filter;
use function array_pop;
use function array_values;
use function count;
use function explode;
use function implode;
use function sprintf;
use function str_ends_with;

/**
 * A class named after a pillar has to be one: `*Facade` extends `AbstractFacade`,
 * `*Factory` extends `AbstractFactory`, and so on. One instance checks one pillar.
 */
final class SuffixExtendsAnalyser implements ClassAnalyserInterface
{
    public function __construct(
        private readonly string $suffix,
        private readonly string $expectedParent,
    ) {
    }

    /**
     * @return list<Violation>
     */
    public function analyse(ClassLike $node, AnalysedClassInterface $class): array
    {
        $classNode = $this->pillarCandidate($node);

        if (!$classNode instanceof Class_) {
            return [];
        }

        $className = $class->name();

        if (!str_ends_with(ShortName::of($className), $this->suffix)) {
            return [];
        }

        // The base class is itself named after the pillar it defines.
        if ($className === $this->expectedParent) {
            return [];
        }

        if (!$this->couldBeResolvedAsThePillar($className)) {
            return [];
        }

        if ($class->extendsClass($this->expectedParent)) {
            return [];
        }

        // A class with another parent cannot extend the pillar: a
        // `GoogleAuthProvider extends AbstractOAuthProvider` has nothing to do with
        // Gacela.
        if ($classNode->extends instanceof Name) {
            return [];
        }

        if ($this->isConfigExtender($classNode)) {
            return [];
        }

        // Only the module's real pillar should extend the base. Any other class
        // would become a second candidate that resolution picks up by name.
        return [
            new Violation(
                sprintf('Class %s should extend %s', $className, $this->expectedParent),
                'gacela.suffixExtends',
                sprintf(
                    "Rename it so it does not end in %s. Extend %s only if it is its module's %s.",
                    $this->suffix,
                    $this->expectedParent,
                    $this->suffix,
                ),
            ),
        ];
    }

    /**
     * A Factory, Config or Provider is found by name, beside the module's Facade:
     * `{Module}{Suffix}` or the bare suffix, `{Module}` being the last segment of the
     * namespace. Any other class with the suffix is never picked up. Every `*Facade` is a
     * candidate, because the caller instantiates it.
     */
    private function couldBeResolvedAsThePillar(string $className): bool
    {
        if ($this->suffix === ResolvableTypes::FACADE) {
            return true;
        }

        $parts = explode('\\', $className);
        $shortName = array_pop($parts);
        $module = $parts === [] ? '' : $parts[count($parts) - 1];

        if ($shortName !== $this->suffix && $shortName !== $module . $this->suffix) {
            return false;
        }

        return $this->hasFacade(implode('\\', $parts), $module);
    }

    /**
     * Resolution starts from a Facade, so a namespace without one is no module: a
     * `LazySeqConfig` beside a `LazySeq` collection is never asked for.
     */
    private function hasFacade(string $namespace, string $module): bool
    {
        foreach ([$module . ResolvableTypes::FACADE, ResolvableTypes::FACADE] as $shortName) {
            $candidate = $namespace . '\\' . $shortName;
            if (FacadeSurface::isFacade($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invokable `extendGacelaConfig()` takes: no parent, no interface, one
     * `__invoke(GacelaConfig)`, and maybe a constructor. `*Config` is its natural name.
     */
    private function isConfigExtender(Class_ $classNode): bool
    {
        $methods = array_values(array_filter(
            $classNode->getMethods(),
            static fn (ClassMethod $method): bool => $method->name->toLowerString() !== '__construct',
        ));

        if (count($methods) !== 1 || $methods[0]->name->toLowerString() !== '__invoke') {
            return false;
        }

        $params = $methods[0]->params;

        return count($params) === 1
            && $params[0]->type instanceof Name
            && ResolvedName::of($params[0]->type) === GacelaConfig::class;
    }

    /**
     * Interfaces, traits and enums cannot extend a class, and an anonymous class has no
     * name.
     */
    private function pillarCandidate(ClassLike $node): ?Class_
    {
        if (!$node instanceof Class_) {
            return null;
        }

        return $node->name instanceof Identifier ? $node : null;
    }
}
