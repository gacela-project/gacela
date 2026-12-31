<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap\Package;

/**
 * What the last discovery did, for `debug:container` and `doctor`, which run
 * after the boot. Static, because discovery runs before the container exists.
 *
 * Reset by {@see PackageDiscovery} right before it discovers, not by
 * `Gacela::bootstrap()`: a second bootstrap may reuse the merged configuration
 * and discover nothing, and the registry must then keep its contents.
 *
 * @internal
 */
final class PackageDiscoveryRegistry
{
    /** @var list<DiscoveredPackage> */
    private static array $discovered = [];

    /** @var list<RefusedPackage> */
    private static array $refused = [];

    private static bool $disabled = false;

    public static function reset(): void
    {
        self::$discovered = [];
        self::$refused = [];
        self::$disabled = false;
    }

    /**
     * `dontDiscover(['*'])`: no declaration was read, so there are no names to list as
     * refused.
     */
    public static function disable(): void
    {
        self::$disabled = true;
    }

    public static function isDisabled(): bool
    {
        return self::$disabled;
    }

    public static function record(DiscoveredPackage $package): void
    {
        self::$discovered[] = $package;
    }

    public static function refuse(RefusedPackage $package): void
    {
        self::$refused[] = $package;
    }

    /**
     * In merge order.
     *
     * @return list<DiscoveredPackage>
     */
    public static function discovered(): array
    {
        return self::$discovered;
    }

    /**
     * Where the discovered packages' attribute members are read: each psr-4
     * namespace with its directories. A refused package contributes none.
     *
     * @return array<string, list<string>>
     */
    public static function sources(): array
    {
        $sources = [];
        foreach (self::$discovered as $package) {
            foreach ($package->sources as $namespace => $directories) {
                $sources[$namespace] = [...$sources[$namespace] ?? [], ...$directories];
            }
        }

        return $sources;
    }

    /**
     * The refused packages' psr-4 directories. A package installed from a path
     * inside the module paths would otherwise be read by the application's own
     * scan, and refusing it would not stop its attribute members.
     *
     * @return list<string>
     */
    public static function refusedDirectories(): array
    {
        $directories = [];
        foreach (self::$refused as $package) {
            foreach ($package->sources as $packageDirectories) {
                $directories = [...$directories, ...$packageDirectories];
            }
        }

        return $directories;
    }

    /**
     * @return list<RefusedPackage>
     */
    public static function refused(): array
    {
        return self::$refused;
    }
}
