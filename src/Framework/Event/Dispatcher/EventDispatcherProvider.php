<?php

declare(strict_types=1);

namespace Gacela\Framework\Event\Dispatcher;

/**
 * Holds the active event dispatcher, so {@see EventDispatchingCapabilities} does
 * not depend on Config, which passes in a lazy resolver at bootstrap. Before
 * that, a NullEventDispatcher answers.
 */
final class EventDispatcherProvider
{
    private static ?EventDispatcherInterface $dispatcher = null;

    private static ?NullEventDispatcher $preBootstrapDispatcher = null;

    /** @var (callable(): EventDispatcherInterface)|null */
    private static $resolver;

    /**
     * @param callable(): EventDispatcherInterface $resolver
     */
    public static function setResolver(callable $resolver): void
    {
        self::$resolver = $resolver;
        // A new setup brings its own listeners; drop the dispatcher built from the previous one.
        self::$dispatcher = null;
    }

    /**
     * Drops the memoized dispatcher, keeping the resolver that built it. The first
     * bootstrap event is dispatched before `gacela.php` is merged, and the
     * dispatcher memoized then would miss the listeners merged later.
     */
    public static function refresh(): void
    {
        self::$dispatcher = null;
    }

    public static function get(): EventDispatcherInterface
    {
        if (self::$dispatcher instanceof EventDispatcherInterface) {
            return self::$dispatcher;
        }

        // Dispatch sites can run before bootstrap (e.g. clearing cache files);
        // without a resolver there is nothing to listen, so stay silent.
        if (self::$resolver === null) {
            return self::$preBootstrapDispatcher ??= new NullEventDispatcher();
        }

        return self::$dispatcher = (self::$resolver)();
    }

    public static function reset(): void
    {
        self::$dispatcher = null;
        self::$resolver = null;
    }
}
