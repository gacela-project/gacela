<?php

declare(strict_types=1);

namespace Gacela\Framework\Config;

use Gacela\Framework\Exception\ConfigDimensionException;

use function getenv;
use function is_string;
use function preg_match;

/**
 * The values selecting this configuration beyond `APP_ENV`, such as a region or
 * a tenant. A project declares the variables, in order; their values select
 * config files and name the merged-config cache.
 *
 * @internal
 */
final class ConfigDimensions
{
    /**
     * The value becomes part of a glob pattern and a filename, so `/` must not get
     * through and leave the config directory.
     */
    private const VALUE_PATTERN = '/^[A-Za-z0-9_.-]*$/D';

    /**
     * @param list<string> $values
     */
    private function __construct(
        private readonly array $values,
    ) {
    }

    /**
     * Read the declared variables, in order, stopping at the first unset one: with
     * no region, a tenant would produce `app-prod--acme.php`.
     *
     * @param list<string> $declaredVariables
     */
    public static function fromEnvironment(array $declaredVariables): self
    {
        $values = [];

        foreach ($declaredVariables as $variable) {
            $value = getenv($variable);

            if (!is_string($value) || $value === '') {
                break;
            }

            self::assertValueCanReachAPath($variable, $value);

            $values[] = $value;
        }

        return new self($values);
    }

    /**
     * Checks a value that becomes part of the config glob and the cache filename.
     * {@see AppEnv::current()} applies it to `APP_ENV`: a value like `../escaped`
     * would write the cache to another directory.
     *
     * @throws ConfigDimensionException
     */
    public static function assertValueCanReachAPath(string $variable, string $value): void
    {
        if (preg_match(self::VALUE_PATTERN, $value) !== 1) {
            throw ConfigDimensionException::invalidValue($variable, $value);
        }
    }

    /**
     * @return list<string>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * The suffixes a config file may carry, most general first.
     *
     * Each one extends the previous: `app-prod-eu.php` refines `app-prod.php`,
     * which refines `app.php`, so the more specific file always wins.
     *
     * @param string $env the environment, which is the first link of the chain
     *
     * @return list<string>
     */
    public function suffixChain(string $env): array
    {
        if ($env === '') {
            return [];
        }

        $chain = [$env];
        $current = $env;

        foreach ($this->values as $value) {
            $current .= '-' . $value;
            $chain[] = $current;
        }

        return $chain;
    }
}
