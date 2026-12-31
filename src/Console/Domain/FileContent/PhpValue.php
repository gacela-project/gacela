<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\FileContent;

use function array_is_list;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function var_export;

/**
 * A PHP value as source on one line. `var_export()` spreads an array over several
 * lines, which breaks generated code, the `debug:dependencies` listing and the
 * `detail` field of the JSON output. Scalars still use it.
 */
final class PhpValue
{
    public static function export(mixed $value): string
    {
        if (is_array($value)) {
            return self::exportArray($value);
        }

        // `var_export()` writes `NULL`, and the generator writes `null` elsewhere
        // in the same file.
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return var_export($value, true);
        }

        // An object or a resource has no literal to write. Described rather
        // than rendered, so it cannot read as source somebody pastes back.
        return is_object($value) ? 'object(' . $value::class . ')' : 'resource';
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function exportArray(array $value): string
    {
        $isList = array_is_list($value);
        $parts = [];

        /** @var mixed $item */
        foreach ($value as $key => $item) {
            // A list writes its values alone: `[0 => 'eur', 1 => 'usd']` is the
            // same array spelled longer, and these are read by people.
            $parts[] = $isList
                ? self::export($item)
                : var_export($key, true) . ' => ' . self::export($item);
        }

        return '[' . implode(', ', $parts) . ']';
    }
}
