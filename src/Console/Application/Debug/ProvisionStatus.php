<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

/**
 * How the container will supply a node of a dependency tree. Answered by the
 * container itself, while {@see ParameterStatus} is read from the type hint of
 * one constructor parameter.
 */
enum ProvisionStatus: string
{
    case Binding = 'binding';
    case Instance = 'instance';
    case Autowired = 'autowired';
    case Unresolvable = 'unresolvable';

    public function isProvided(): bool
    {
        return $this !== self::Unresolvable;
    }
}
