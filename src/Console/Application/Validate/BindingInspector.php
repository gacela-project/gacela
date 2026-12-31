<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Validate;

use Gacela\Console\Domain\ClassLoading\ClassLoadFailures;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Throwable;

use function class_exists;
use function class_implements;
use function class_parents;
use function get_debug_type;
use function implode;
use function interface_exists;
use function is_callable;
use function is_object;
use function is_string;
use function is_subclass_of;
use function sprintf;

/**
 * What is wrong with one `addBinding()`, for `validate:config` and for
 * `doctor`. Nothing reads the class name of a binding until somebody asks for
 * the id, and a class that does not exist then gives null.
 */
final class BindingInspector
{
    public const NO_SUCH_CLASS = 'Binding value class does not exist';

    /**
     * @param string|callable|object $value
     */
    public function inspect(string $key, mixed $value): ValidationFinding
    {
        try {
            return $this->findingFor($key, $value);
        } catch (Throwable $throwable) {
            // To ask for a class runs its file, and the next binding still counts.
            return ValidationFinding::error('Binding names a class that cannot be loaded', sprintf(
                '%s -> %s: %s (%s:%d)',
                $key,
                is_string($value) ? $value : get_debug_type($value),
                $throwable->getMessage(),
                $throwable->getFile(),
                $throwable->getLine(),
            ));
        }
    }

    /**
     * The search for modules ran the files of the project before, and one that
     * stopped halfway cannot run again: "Cannot redeclare class" ends the process.
     *
     * @param string|callable|object $value
     */
    private function findingFor(string $key, mixed $value): ValidationFinding
    {
        if (is_string($value)) {
            $reason = ClassLoadFailures::reasonFor($value);
            if ($reason !== null) {
                return ValidationFinding::error(
                    'Binding names a class that cannot be loaded',
                    sprintf('%s -> %s: %s', $key, $value, $reason),
                );
            }

            if (!ScannedClass::exists($value) || !class_exists($value, false)) {
                return ValidationFinding::error(
                    self::NO_SUCH_CLASS,
                    sprintf('%s -> %s', $key, $value),
                );
            }

            if ($value !== $key && ScannedClass::exists($key) && !is_subclass_of($value, $key)) {
                return ValidationFinding::warning(
                    'Warning: Binding value may not be compatible with key',
                    sprintf('%s -> %s', $key, $value),
                    [
                        sprintf('expected %s: %s', interface_exists($key, false) ? 'interface' : 'class', $key),
                        sprintf('actual:       %s', $this->describeTypeChain($value)),
                        sprintf('hint:         make %s extend or implement %s', $value, $key),
                    ],
                );
            }
        } elseif (is_object($value)
            // Callable objects (factories) are always valid; other objects must be instances of the key.
            && !is_callable($value) && ScannedClass::exists($key) && !($value instanceof $key)
        ) {
            return ValidationFinding::error('Binding object is not instance of key', $key);
        }

        // The tick means this binding had nothing to report, so it is not
        // printed beside a warning about the same key -- that reads as the
        // warning being withdrawn.
        return ValidationFinding::ok('', $key);
    }

    /**
     * @param class-string $className the caller has already checked it exists
     */
    private function describeTypeChain(string $className): string
    {
        $parents = class_parents($className) ?: [];
        $interfaces = class_implements($className) ?: [];

        $parts = [$className];
        if ($parents !== []) {
            $parts[] = 'extends ' . implode(' -> ', $parents);
        }

        if ($interfaces !== []) {
            $parts[] = 'implements ' . implode(', ', $interfaces);
        }

        return implode(' | ', $parts);
    }
}
