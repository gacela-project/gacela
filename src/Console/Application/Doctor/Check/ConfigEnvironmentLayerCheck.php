<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Framework\Config\EnvironmentLayer;

use function count;
use function explode;
use function implode;
use function sprintf;

/**
 * Lists the files a base config path matched and the base layer does not read,
 * because their name says they belong to an environment; see
 * {@see EnvironmentLayer} for the rule.
 *
 * A file like `config/app-extra.php` may not be meant that way. Every excluded
 * file is named with its base file and the values that load it, so the project
 * can rename it.
 *
 * A pass, not a warning: every project that uses `APP_ENV` has such files, and a
 * warning would fail `doctor --strict`.
 */
final class ConfigEnvironmentLayerCheck implements HealthCheck
{
    /**
     * @param list<EnvironmentLayer> $excludedLayers
     * @param list<string> $configDimensions declared with `addConfigDimension()`, in chain order
     */
    public function __construct(
        private readonly array $excludedLayers,
        private readonly array $configDimensions,
    ) {
    }

    public function name(): string
    {
        return 'config environment layers';
    }

    public function run(): CheckResult
    {
        if ($this->excludedLayers === []) {
            return CheckResult::ok(
                $this->name(),
                'no config file is treated as an environment layer of another',
            );
        }

        return CheckResult::ok(
            $this->name(),
            array_map(
                fn (EnvironmentLayer $layer): string => sprintf(
                    '%s matches a base config path but is excluded from it: an environment layer of %s, read only when %s',
                    $layer->path,
                    $layer->basePath,
                    $this->whenLoaded($layer->suffix),
                ),
                $this->excludedLayers,
            ),
            'A file named after another one plus -<suffix> is read only in that environment. If one of these is not an environment layer, rename it or give it its own addAppConfig() path.',
        );
    }

    /**
     * The values that load one layer: `APP_ENV`, then each declared dimension in
     * declaration order.
     *
     * With more segments than variables the split is unknown, because a hyphen is
     * legal in an environment name, so the suffix is printed as it stands.
     */
    private function whenLoaded(string $suffix): string
    {
        $variables = ['APP_ENV', ...$this->configDimensions];
        $segments = explode('-', $suffix);

        if (count($segments) > count($variables)) {
            return sprintf('the environment chain resolves to "%s"', $suffix);
        }

        $pairs = [];
        foreach ($segments as $index => $segment) {
            $pairs[] = $variables[$index] . '=' . $segment;
        }

        return implode(' and ', $pairs);
    }
}
