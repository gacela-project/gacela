<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\Provider;

use Gacela\Framework\ClassResolver\ClassResolverExceptionTrait;
use RuntimeException;

use function sprintf;

final class ProviderNotFoundException extends RuntimeException
{
    use ClassResolverExceptionTrait;

    /**
     * @param object|class-string $caller
     * @param string $requestedId what the caller asked getProvidedDependency() for
     */
    public function __construct(object|string $caller, string $requestedId = '')
    {
        $asked = $requestedId === ''
            ? ''
            : sprintf("Nothing provides \"%s\": the module has no Provider.\n", $requestedId);

        parent::__construct($asked . $this->buildMessage($caller, 'Provider'));
    }
}
