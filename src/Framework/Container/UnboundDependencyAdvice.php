<?php

declare(strict_types=1);

namespace Gacela\Framework\Container;

use Closure;
use Gacela\Container\Exception\DependencyNotFoundException;

use function preg_replace;
use function str_replace;

/**
 * The container package tells the reader to call `$container->bind()`, which is
 * right for the package on its own. A Gacela project binds in `gacela.php`.
 *
 * @internal
 */
final class UnboundDependencyAdvice
{
    private const PACKAGE_ADVICE = '/Bind it to a concrete class:\n  \$container->bind\(/';

    private const GACELA_ADVICE = "Bind it to a concrete class in gacela.php:\n  \\\$config->addBinding(";

    private const PACKAGE_DOCS = 'https://github.com/gacela-project/container/blob/main/docs/bindings.md';

    private const GACELA_DOCS = 'https://github.com/gacela-project/gacela/blob/main/docs/container-configuration.md';

    /**
     * For a call whose documented exceptions leave out the one that building
     * the service throws.
     *
     * @param Closure(): mixed $resolve
     */
    public static function around(Closure $resolve): mixed
    {
        try {
            return $resolve();
        } catch (DependencyNotFoundException $dependencyNotFoundException) {
            throw self::applyTo($dependencyNotFoundException);
        }
    }

    /**
     * The same exception type, so an existing catch keeps working. A message
     * without the package's advice is returned untouched.
     */
    public static function applyTo(DependencyNotFoundException $exception): DependencyNotFoundException
    {
        $message = $exception->getMessage();
        $rewritten = (string) preg_replace(self::PACKAGE_ADVICE, self::GACELA_ADVICE, $message);

        if ($rewritten === $message) {
            return $exception;
        }

        return new DependencyNotFoundException(
            str_replace(self::PACKAGE_DOCS, self::GACELA_DOCS, $rewritten),
            0,
            $exception,
        );
    }
}
