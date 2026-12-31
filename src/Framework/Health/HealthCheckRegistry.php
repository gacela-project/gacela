<?php

declare(strict_types=1);

namespace Gacela\Framework\Health;

use Gacela\Container\ContainerInterface;
use ReflectionClass;
use Throwable;

use function class_exists;
use function interface_exists;
use function is_a;

/**
 * Tracks health checks registered through GacelaConfig::addHealthCheck()
 * so they can be resolved into a HealthChecker at runtime.
 */
final class HealthCheckRegistry
{
    /** @var list<class-string<ModuleHealthCheckInterface>|ModuleHealthCheckInterface> */
    private static array $checks = [];

    /**
     * @param class-string<ModuleHealthCheckInterface>|ModuleHealthCheckInterface $check
     */
    public static function register(string|ModuleHealthCheckInterface $check): void
    {
        self::$checks[] = $check;
    }

    public static function reset(): void
    {
        self::$checks = [];
    }

    /**
     * @return list<class-string<ModuleHealthCheckInterface>|ModuleHealthCheckInterface>
     */
    public static function all(): array
    {
        return self::$checks;
    }

    /**
     * @param ?ContainerInterface $container used to resolve registered class-string checks;
     *                                       when null, checks are instantiated directly
     */
    public static function createHealthChecker(?ContainerInterface $container = null): HealthChecker
    {
        return new HealthChecker(self::resolveAll($container));
    }

    /**
     * @return list<ModuleHealthCheckInterface>
     */
    private static function resolveAll(?ContainerInterface $container): array
    {
        $resolved = [];

        foreach (self::$checks as $check) {
            if ($check instanceof ModuleHealthCheckInterface) {
                $resolved[] = $check;
                continue;
            }

            try {
                $resolved[] = self::instantiate($check, $container);
            } catch (Throwable $exception) {
                $resolved[] = new UnbuildableHealthCheck($check, $exception);
            }
        }

        return $resolved;
    }

    /**
     * The registry stores whatever `addHealthCheck()` was handed. Its
     * `class-string<ModuleHealthCheckInterface>` annotation is a promise from
     * the caller, not a verified fact, so this takes a bare `class-string` and
     * checks both halves of that promise at runtime.
     *
     * @param class-string $className
     *
     * @throws HealthCheckNotResolvableException
     */
    private static function instantiate(string $className, ?ContainerInterface $container): ModuleHealthCheckInterface
    {
        // Checked before anything is built: building a class that is not a
        // check ran its constructor for nothing, then built it again without
        // arguments and failed with that error instead of this one.
        if (!is_a($className, ModuleHealthCheckInterface::class, true)) {
            throw class_exists($className, false) || interface_exists($className, false)
                ? HealthCheckNotResolvableException::notAHealthCheck($className)
                : HealthCheckNotResolvableException::classNotFound($className);
        }

        return self::build($className, $container);
    }

    /**
     * @param class-string<ModuleHealthCheckInterface> $className
     */
    private static function build(string $className, ?ContainerInterface $container): ModuleHealthCheckInterface
    {
        $reflection = new ReflectionClass($className);

        if ($container instanceof ContainerInterface && ($reflection->isInstantiable() || $container->has($className))) {
            /** @var mixed $instance */
            $instance = $container->get($className);
            if ($instance instanceof ModuleHealthCheckInterface) {
                return $instance;
            }
        }

        if (!$reflection->isInstantiable()) {
            throw HealthCheckNotResolvableException::notInstantiable($className);
        }

        return $reflection->newInstance();
    }
}
