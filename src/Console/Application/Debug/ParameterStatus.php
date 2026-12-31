<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Debug;

enum ParameterStatus: string
{
    case Bound = 'bound';
    case Autowirable = 'autowirable';
    case HasDefault = 'default';
    case Inject = 'inject';
    case NoTypeHint = 'no-type-hint';
    case ScalarWithoutDefault = 'scalar-without-default';
    case UnboundInterface = 'unbound-interface';
    case MissingType = 'missing-type';
    case UnsupportedType = 'unsupported-type';

    public function isResolvable(): bool
    {
        return match ($this) {
            self::Bound, self::Autowirable, self::HasDefault, self::Inject => true,
            default => false,
        };
    }

    /**
     * Union and intersection types are not walked, so nothing is known about such a
     * parameter. A check must not fail a build over it.
     */
    public function isNotInspected(): bool
    {
        return $this === self::UnsupportedType;
    }

    /**
     * The container cannot satisfy this parameter. `MissingType` is included: a type
     * that does not exist is a typo or a deleted class.
     */
    public function isFault(): bool
    {
        return !$this->isResolvable() && !$this->isNotInspected();
    }
}
