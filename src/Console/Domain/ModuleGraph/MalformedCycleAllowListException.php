<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\ModuleGraph;

use RuntimeException;

use function implode;
use function in_array;
use function sprintf;

final class MalformedCycleAllowListException extends RuntimeException
{
    /**
     * The file's shape, before any entry is judged. Typical mistakes are
     * `{"cycles": [...]}`, because `--rules` takes an object with a key, and a single
     * entry without the array around it.
     *
     * @param list<array-key> $keys
     */
    public static function notAListOfEntries(array $keys): self
    {
        $looksLikeOneEntry = in_array('modules', $keys, true) || in_array('reason', $keys, true);

        return new self(sprintf(
            'The allowed-cycles file must be a JSON array of entries, each with "modules" and "reason" — found an object with keys: %s.%s',
            implode(', ', $keys),
            $looksLikeOneEntry
                ? ' That looks like a single entry: wrap it in [ ].'
                : ' Note that --rules takes an object, and this one takes the array directly.',
        ));
    }

    public static function entryIsNotAnObject(int $position): self
    {
        return new self(sprintf('Allowed-cycle entry #%d must be an object with "modules" and "reason".', $position));
    }

    public static function missingModules(int $position): self
    {
        return new self(sprintf('Allowed-cycle entry #%d must list at least two "modules".', $position));
    }

    public static function missingReason(int $position): self
    {
        return new self(sprintf(
            'Allowed-cycle entry #%d needs a non-empty "reason": an allowance nobody justified is indistinguishable from a cycle nobody noticed.',
            $position,
        ));
    }
}
