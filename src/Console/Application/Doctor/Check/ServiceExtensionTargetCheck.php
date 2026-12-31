<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Application\Doctor\ProviderServices;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Framework\Container\Container;

use function array_flip;
use function count;
use function sprintf;

/**
 * Every `extendService()` id, checked against what some Provider actually
 * `set()`s.
 *
 * An extension on an id nothing ever stores is accepted, scheduled on every
 * scope, and applied nowhere -- no exception, no event (#683). No runtime
 * moment can prove the miss, because module scopes build lazily and an
 * optional module may provide the id only in some deployments; a diagnostic
 * command can afford what the runtime cannot: running every discovered
 * Provider once, eagerly, into a throwaway scope.
 *
 * The union is `getRegisteredServices()` on purpose, not the broader
 * `provides()`: the extension queue drains only through `set()`, so an id
 * registered via `bind()`/`singleton()` is a real registration whose
 * extension still never applies -- exactly what this check exists to say.
 *
 * An id both registered at application level and `set()` by a Provider is
 * the other silent miss: a module scope skips extensions on ids the
 * application container provides, so the Provider's value is never extended.
 */
final class ServiceExtensionTargetCheck implements HealthCheck
{
    /**
     * @param list<AppModule> $modules
     * @param list<string> $extensionIds ids passed to extendService()
     * @param list<string> $appContainerServiceIds ids the app container itself stores
     * @param array<class-string, list<string>> $providerScopedIds ids passed to extendProviderService(), by provider
     * @param list<string> $appBindingIds ids the application binds with addBinding()
     */
    public function __construct(
        private readonly array $modules,
        private readonly array $extensionIds,
        private readonly array $appContainerServiceIds,
        private readonly array $providerScopedIds = [],
        private readonly array $appBindingIds = [],
    ) {
    }

    public function name(): string
    {
        return 'service extensions';
    }

    public function run(): CheckResult
    {
        if ($this->extensionIds === [] && $this->providerScopedIds === []) {
            return CheckResult::ok($this->name(), 'no service extensions registered');
        }

        $warnings = [];
        $appLevel = array_flip($this->appContainerServiceIds);
        $provided = $appLevel;
        $extended = array_flip($this->extensionIds);
        $onlyBound = array_diff_key(array_flip($this->appBindingIds), $appLevel);

        foreach ($this->modules as $module) {
            $providerClass = $module->providerClass();
            if ($providerClass === null) {
                continue;
            }

            foreach (ProviderServices::registeredBy($providerClass, $warnings) as $id) {
                if (isset($extended[$id], $appLevel[$id])) {
                    $warnings[] = sprintf(
                        "'%s' is extended and registered at application level, so %s's own registration is never extended -- that module gets the unextended service",
                        $id,
                        $providerClass,
                    );
                }

                $provided[$id] = true;
            }
        }

        foreach ($this->extensionIds as $extensionId) {
            // A Provider that set()s the id does not help: a module scope skips
            // extensions on every id the application provides, a binding included.
            if (isset($onlyBound[$extensionId])) {
                $warnings[] = sprintf(
                    "'%s' is extended and bound with addBinding() -- an extension never applies to a binding, so register the id with addLazy() or addFactory() instead",
                    $extensionId,
                );
            } elseif (!isset($provided[$extensionId])) {
                $warnings[] = sprintf(
                    "'%s' is extended, and no Provider set()s it -- the extension will never apply",
                    $extensionId,
                );
            }
        }

        $scopedCount = 0;
        foreach ($this->providerScopedIds as $providerClass => $ids) {
            $registered = array_flip(ProviderServices::registeredBy($providerClass, $warnings));

            foreach ($ids as $id) {
                ++$scopedCount;

                if (isset($registered[$id])) {
                    continue;
                }

                $warnings[] = sprintf(
                    "'%s' is extended on %s, which never set()s it -- the extension will never apply",
                    $id,
                    $providerClass,
                );
            }
        }

        if ($warnings !== []) {
            return CheckResult::warn(
                $this->name(),
                $warnings,
                "check the id for a typo; an extension only applies once some Provider set()s that id -- bind() and singleton() do not drain it; an id registered at application level is extended there only, so drop that registration or the Provider's",
            );
        }

        return CheckResult::ok(
            $this->name(),
            sprintf('%d extension id(s) matched', count($this->extensionIds) + $scopedCount),
        );
    }
}
