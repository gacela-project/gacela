<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

/**
 * What an `#[Inject]` says about a parameter.
 *
 * `$exists` is null when the attribute names no class. The container then
 * resolves the parameter's own type, and this does not say whether it can.
 *
 * @internal
 */
final class InjectedImplementation
{
    /**
     * @param ?bool $exists true when the named class is there, false when it is
     *                      not, null when the attribute names none
     */
    public function __construct(
        public readonly string $detail,
        public readonly ?bool $exists,
    ) {
    }
}
