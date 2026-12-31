<?php

declare(strict_types=1);

namespace Gacela\Framework\Exception;

use RuntimeException;

use function implode;
use function sprintf;

final class PluginStackException extends RuntimeException
{
    /**
     * @param list<string> $attributeMembers classes carrying `#[Plugin($contract)]`, which only
     *                                      join a declared stack: the usual reason to land here
     * @param string $rootDir the root directory of the application, to tell when it is the wrong one
     */
    public static function notDeclared(string $contract, array $attributeMembers = [], string $rootDir = ''): self
    {
        if ($attributeMembers !== []) {
            return new self(sprintf(
                'No plugin stack is declared for "%s", and #[Plugin(%s::class)] only joins a declared one: %s. '
                . 'Declare the stack in gacela.php, empty if the attributes fill it: addPluginStack(%s::class, []).',
                $contract,
                $contract,
                implode(', ', $attributeMembers),
                $contract,
            ) . ErrorSuggestionHelper::configFileElsewhere($rootDir));
        }

        return new self(sprintf(
            'No plugin stack is declared for "%s". Declare one in gacela.php with '
            . 'addPluginStack(%s::class, [...]).',
            $contract,
            $contract,
        ) . ErrorSuggestionHelper::configFileElsewhere($rootDir));
    }

    /**
     * The container answers `null` for a missing class, usually a typo. Without this
     * the message would say "does not implement it".
     */
    public static function classDoesNotExist(string $className, string $contract): self
    {
        return new self(sprintf(
            '"%s" is registered in the "%s" plugin stack, and no such class exists.',
            $className,
            $contract,
        ) . ErrorSuggestionHelper::addHelpfulTip('class_not_found'));
    }

    public static function doesNotImplementContract(string $className, string $contract): self
    {
        return new self(sprintf(
            '"%s" is registered in the "%s" plugin stack and does not implement it.',
            $className,
            $contract,
        ));
    }
}
