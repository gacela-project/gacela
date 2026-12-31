<?php

declare(strict_types=1);

namespace Gacela\Console\Domain\FileContent;

use Gacela\Console\Domain\FilenameSanitizer\FilenameSanitizer;

use function array_values;
use function in_array;
use function preg_replace;
use function strtolower;

/**
 * Which file on disk holds the stub for which generated class, built-in or
 * published by the project.
 *
 * A kind the project declared follows the same rule, `Exporter` =>
 * `exporter-maker.txt`. Nothing ships under that name, so it can only be
 * generated once the project writes that stub.
 */
final class StubFiles
{
    public const SERVICE_SUBDIRECTORY = 'service';

    /**
     * @param list<string> $declaredKinds the kinds this project declared, beyond the pillars
     *
     * @return array<string, string> generated filename => stub file, relative to the stubs directory
     */
    public static function basic(array $declaredKinds = []): array
    {
        $files = [
            FilenameSanitizer::FACADE => 'facade-maker.txt',
            FilenameSanitizer::FACTORY => 'factory-maker.txt',
            FilenameSanitizer::CONFIG => 'config-maker.txt',
            FilenameSanitizer::PROVIDER => 'provider-maker.txt',
        ];

        foreach ($declaredKinds as $kind) {
            $files[$kind] = self::stubFileFor($kind);
        }

        return $files;
    }

    /**
     * The file a kind's stub is published as: lower case, hyphenated where the
     * name changes case, which is what the shipped names already look like.
     */
    public static function stubFileFor(string $kind): string
    {
        $hyphenated = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', $kind);

        return strtolower($hyphenated ?? $kind) . '-maker.txt';
    }

    /**
     * @return array<string, string>
     */
    public static function service(): array
    {
        return [
            FilenameSanitizer::FACADE => self::SERVICE_SUBDIRECTORY . '/facade-maker.txt',
            FilenameSanitizer::FACTORY => self::SERVICE_SUBDIRECTORY . '/factory-maker.txt',
            FilenameSanitizer::CONFIG => 'config-maker.txt',
            FilenameSanitizer::PROVIDER => 'provider-maker.txt',
            'Service' => self::SERVICE_SUBDIRECTORY . '/service-maker.txt',
            'FacadeTest' => self::SERVICE_SUBDIRECTORY . '/facade-test-maker.txt',
        ];
    }

    /**
     * Every stub the scaffolder reads, each named once however many templates
     * use it.
     *
     * @param list<string> $declaredKinds
     *
     * @return list<string>
     */
    public static function all(array $declaredKinds = []): array
    {
        $files = [];

        foreach ([...array_values(self::basic($declaredKinds)), ...array_values(self::service())] as $file) {
            if (!in_array($file, $files, true)) {
                $files[] = $file;
            }
        }

        return $files;
    }
}
