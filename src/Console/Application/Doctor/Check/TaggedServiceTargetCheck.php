<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Application\Doctor\ProviderServices;
use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\ClassLoading\ScannedClass;
use Gacela\Framework\Container\Container;

use function array_flip;
use function sprintf;

/**
 * Checks that every id given to `tag()` can be resolved. `Container::tagged()`
 * yields `null` for an id that names nothing, and the module that reads the tag
 * fails with a call on null.
 *
 * An id is valid when a Provider `set()`s it or when it names a class. Like
 * {@see ServiceExtensionTargetCheck}, this runs every Provider in a throwaway
 * scope.
 */
final class TaggedServiceTargetCheck implements HealthCheck
{
    /**
     * @param list<AppModule> $modules
     * @param array<string, list<string>> $tags ids grouped by tag name
     * @param list<string> $appContainerServiceIds ids the app container itself stores
     */
    public function __construct(
        private readonly array $modules,
        private readonly array $tags,
        private readonly array $appContainerServiceIds,
    ) {
    }

    public function name(): string
    {
        return 'tagged services';
    }

    public function run(): CheckResult
    {
        if ($this->tags === []) {
            return CheckResult::ok($this->name(), 'no tagged services registered');
        }

        $warnings = [];
        $provided = array_flip($this->appContainerServiceIds);

        foreach ($this->modules as $module) {
            $providerClass = $module->providerClass();
            if ($providerClass === null) {
                continue;
            }

            foreach (ProviderServices::registeredBy($providerClass, $warnings) as $id) {
                $provided[$id] = true;
            }
        }

        $tagged = 0;
        foreach ($this->tags as $tag => $ids) {
            foreach ($ids as $id) {
                ++$tagged;
                if (isset($provided[$id])) {
                    continue;
                }

                if (ScannedClass::exists($id)) {
                    continue;
                }

                $warnings[] = sprintf(
                    "'%s' is tagged '%s', and nothing answers it -- no Provider registers it and no such class exists",
                    $id,
                    $tag,
                );
            }
        }

        if ($warnings !== []) {
            return CheckResult::warn(
                $this->name(),
                $warnings,
                'check the id for a typo; an id nothing answers resolves to null, and the group carrying it fails wherever it is iterated',
            );
        }

        return CheckResult::ok($this->name(), sprintf('%d tagged id(s) answered', $tagged));
    }
}
