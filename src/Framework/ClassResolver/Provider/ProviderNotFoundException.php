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
     * @param bool $isRegistered whether the application has that id
     */
    public function __construct(object|string $caller, string $requestedId = '', bool $isRegistered = false)
    {
        $asked = match (true) {
            $requestedId === '' => '',
            $isRegistered => sprintf("\"%s\" is registered for the application, and a module reads it through its Provider. This one has none: an empty Provider is enough.\n", $requestedId),
            default => sprintf("Nothing provides \"%s\": the module has no Provider.\n", $requestedId),
        };

        parent::__construct($asked . $this->buildMessage($caller, 'Provider'));
    }
}
