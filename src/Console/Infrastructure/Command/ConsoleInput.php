<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Symfony\Component\Console\Input\InputInterface;

use function is_string;

/**
 * Reads console arguments and options as strings. Symfony types them as `mixed`;
 * the Gacela commands only declare scalar ones, so a non-string value means
 * "absent" and becomes the empty string.
 */
final class ConsoleInput
{
    public static function argument(InputInterface $input, string $name): string
    {
        return self::asString($input->getArgument($name));
    }

    public static function option(InputInterface $input, string $name): string
    {
        return self::asString($input->getOption($name));
    }

    /**
     * The output format, with `--json` as a spelling of `--format=json`.
     */
    public static function format(InputInterface $input, string $default = 'text'): string
    {
        if ($input->hasOption('json') && $input->getOption('json') === true) {
            return 'json';
        }

        if (!$input->hasOption('format')) {
            return $default;
        }

        $format = self::option($input, 'format');

        return $format === '' ? $default : $format;
    }

    private static function asString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
