<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

use Gacela\Framework\Container\Container;
use Gacela\Framework\Exception\CircularProvidesException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

use function array_pop;
use function array_slice;

/**
 * Scans #[Provides] attributes on a provider and registers each annotated
 * method into the given Container as a lazy service factory.
 *
 * @internal
 *
 * @psalm-type ProvidesEntry = array{id: string, method: ReflectionMethod, needsContainer: bool}
 *
 * @psalm-import-type ProvidesFrame from CircularProvidesException
 */
final class ProvidesScanner
{
    /** @var array<class-string, list<ProvidesEntry>> */
    private static array $cache = [];

    /**
     * The provided methods currently running, outermost first. Empty between
     * resolutions.
     *
     * @var list<ProvidesFrame>
     */
    private static array $resolving = [];

    public static function scan(object $provider, Container $container): void
    {
        foreach (self::entriesFor(new ReflectionClass($provider)) as $entry) {
            $method = $entry['method'];
            $id = $entry['id'];

            $callback = $entry['needsContainer']
                ? static fn (Container $c): mixed => self::provide($provider, $method, $id, $c)
                : static fn (): mixed => self::provide($provider, $method, $id, null);

            $container->set($id, $callback);
        }
    }

    /**
     * Which services a provider class declares, without instantiating it. Public so
     * the IDE metadata scanner lists the same ones the container registers.
     *
     * @param ReflectionClass<object> $reflection
     *
     * @return list<ProvidesEntry>
     */
    public static function entriesFor(ReflectionClass $reflection): array
    {
        $class = $reflection->getName();

        if (isset(self::$cache[$class])) {
            return self::$cache[$class];
        }

        $entries = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(Provides::class) as $attribute) {
                $instance = $attribute->newInstance();

                $entries[] = [
                    'id' => $instance->id,
                    'method' => $method,
                    'needsContainer' => self::needsContainer($method),
                ];
            }
        }

        return self::$cache[$class] = $entries;
    }

    /**
     * One provider call. Without the guard, a method that asks the container for its
     * own id recurses until PHP fails with an error that names neither the provider
     * nor the id.
     */
    private static function provide(object $provider, ReflectionMethod $method, string $id, ?Container $container): mixed
    {
        $frame = ['id' => $id, 'provider' => $provider::class, 'method' => $method->getName()];

        self::guardAgainstCycle($frame);

        self::$resolving[] = $frame;

        try {
            return $container instanceof Container
                ? $method->invoke($provider, $container)
                : $method->invoke($provider);
        } finally {
            array_pop(self::$resolving);
        }
    }

    /**
     * Matched on the declaration, not on the id: two modules may provide the same
     * id, and one may resolve the other's.
     *
     * @param ProvidesFrame $frame
     */
    private static function guardAgainstCycle(array $frame): void
    {
        foreach (self::$resolving as $index => $running) {
            if ($running === $frame) {
                // The frame it came back to, then everything the loop went
                // through after it.
                throw CircularProvidesException::detected([$running, ...array_slice(self::$resolving, $index + 1)]);
            }
        }
    }

    private static function needsContainer(ReflectionMethod $method): bool
    {
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && is_a(Container::class, $type->getName(), true)) {
                return true;
            }
        }

        return false;
    }
}
