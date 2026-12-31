<?php

declare(strict_types=1);

namespace Gacela\StaticAnalysis\Rules;

use Gacela\StaticAnalysis\AnalysedClassInterface;
use Gacela\StaticAnalysis\CacheableAttribute;
use Gacela\StaticAnalysis\MethodAnalyserInterface;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;

use function count;
use function preg_match_all;
use function sprintf;

/**
 * A `#[Cacheable]` key that never mentions the arguments, on a method that has them.
 * The first caller's result is then returned to all the others.
 *
 * ```php
 * #[Cacheable(ttl: 60, key: 'user')]
 * public function getUser(int $id): array   // getUser(2) answers with user 1
 * ```
 *
 * Put the argument in the key with `{0}`, or drop `key`: the default one includes
 * the arguments.
 */
final class CacheableKeyIgnoresArgumentsAnalyser implements MethodAnalyserInterface
{
    /** `Cacheable::__construct(int $ttl, ?string $key)` */
    private const KEY_POSITION = 1;

    /**
     * @return list<Violation>
     */
    public function analyse(ClassMethod $method, AnalysedClassInterface $class): array
    {
        if ($method->params === []) {
            return [];
        }

        $key = $this->declaredKey($method);

        if ($key === null) {
            return [];
        }

        $indexes = $this->placeholderIndexes($key);

        if ($indexes === []) {
            return [$this->noPlaceholder($key, $class, $method)];
        }

        // A variadic takes as many arguments as the call site passes, so no
        // index can be shown to be out of range from the declaration alone.
        $count = count($method->params);
        if ($method->params[$count - 1]->variadic) {
            return [];
        }

        foreach ($indexes as $index) {
            if ($index < $count) {
                return [];
            }
        }

        return [$this->everyPlaceholderOutOfRange($key, $count, $class, $method)];
    }

    /**
     * `{N}` interpolates `$args[N] ?? ''`, so an index the method has no argument for
     * gives the same key on every call.
     */
    private function everyPlaceholderOutOfRange(
        string $key,
        int $count,
        AnalysedClassInterface $class,
        ClassMethod $method,
    ): Violation {
        return new Violation(
            sprintf(
                'The #[Cacheable] key "%s" on %s::%s() has no placeholder within the %d argument%s the method takes, so every call shares one entry and the first result is served to all of them',
                $key,
                $class->name(),
                $method->name->toString(),
                $count,
                $count === 1 ? '' : 's',
            ),
            'gacela.cacheableKeyIgnoresArguments',
            sprintf('Use a placeholder the method has an argument for: {0} to {%d}.', $count - 1),
        );
    }

    private function noPlaceholder(
        string $key,
        AnalysedClassInterface $class,
        ClassMethod $method,
    ): Violation {
        return new Violation(
            sprintf(
                'The #[Cacheable] key "%s" on %s::%s() does not mention the arguments, so every call shares one entry and the first result is served to all of them',
                $key,
                $class->name(),
                $method->name->toString(),
            ),
            'gacela.cacheableKeyIgnoresArguments',
            sprintf('Put the argument in the key, as "%s:{0}", or drop `key` so the trait derives one from the arguments.', $key),
        );
    }

    /**
     * The indexes of the `{N}` placeholders, read with the pattern the trait
     * interpolates with, so `{id}` does not count.
     *
     * @return list<numeric-string>
     */
    private function placeholderIndexes(string $key): array
    {
        preg_match_all('/\{(\d+)\}/', $key, $matches);

        return $matches[1];
    }

    /**
     * The literal key of a `#[Cacheable]` on this method, or null when there is none. A
     * constant or a concatenation gives null too, because its value is not known here.
     */
    private function declaredKey(ClassMethod $method): ?string
    {
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (!CacheableAttribute::isOn($attribute)) {
                    continue;
                }

                // Named, or second by position: `#[Cacheable(60, 'user')]`.
                foreach ($attribute->args as $position => $arg) {
                    $isKey = $arg->name instanceof Identifier
                        ? $arg->name->toString() === 'key'
                        : $position === self::KEY_POSITION;

                    if ($isKey && $arg->value instanceof String_) {
                        return $arg->value->value;
                    }
                }
            }
        }

        return null;
    }

}
