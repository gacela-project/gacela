<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\DocBlockService;

use RuntimeException;

use function sprintf;
use function strrpos;
use function substr;

final class MissingClassDefinitionException extends RuntimeException
{
    public static function missingDefinition(string $className, string $method, string $found): self
    {
        $detail = $found === '' ? '' : sprintf(' (Found: `%s`)', $found);
        $shortName = self::shortNameOf($className);

        return new self("
Missing the concrete return type for the method `{$method}()`{$detail}.

Class: `{$className}`

Declare what it returns with the #[ServiceMap] attribute:

   use Gacela\Framework\ServiceResolver\ServiceMap;

   #[ServiceMap(method: '{$method}', className: TheReturnedClass::class)]
   final class {$shortName}

Learn more: https://gacela-project.com/docs/service-map
");
    }

    private static function shortNameOf(string $className): string
    {
        $position = strrpos($className, '\\');

        return $position === false ? $className : substr($className, $position + 1);
    }
}
