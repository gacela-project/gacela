<?php

declare(strict_types=1);

namespace Gacela\Framework\ClassResolver\DocBlockService;

use Gacela\Framework\AbstractConfig;
use Gacela\Framework\AbstractFactory;

final class DocBlockParser
{
    public function getClassFromMethod(string $docBlock, string $method): string
    {
        if ($docBlock === '') {
            return '';
        }

        $classFromMethod = $this->returnTypeOfMethodTag($docBlock, $method);

        if ($classFromMethod !== '') {
            return $classFromMethod;
        }

        if ($method === 'getFactory') {
            $factoryType = $this->parseFacadeTemplate($docBlock);
            if ($factoryType !== '') {
                return $factoryType;
            }

            return AbstractFactory::class;
        }

        if ($method === 'getConfig') {
            $configType = $this->parseFactoryTemplate($docBlock);
            if ($configType !== '') {
                return $configType;
            }

            return AbstractConfig::class;
        }

        return '';
    }

    /**
     * The return type of `@method <type> <name>(`, or an empty string when the
     * docblock declares no such tag. A sentence that mentions the method does not
     * count.
     *
     * `\b` rather than a required `(`, because the tag may be written without a
     * parameter list. It also keeps `getFacadeExtended` from answering for
     * `getFacade`.
     */
    private function returnTypeOfMethodTag(string $docBlock, string $method): string
    {
        // Callers pass the method with or without the parentheses.
        $name = rtrim($method, '()');

        $pattern = '#@method\s+(?:static\s+)?([^\s(]+)\s+' . preg_quote($name, '#') . '\b#';

        if (preg_match($pattern, $docBlock, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    private function parseFacadeTemplate(string $docBlock): string
    {
        if (preg_match('/@extends\s+[^<]*AbstractFacade<\s*([^>\s]+)\s*>/i', $docBlock, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    private function parseFactoryTemplate(string $docBlock): string
    {
        if (preg_match('/@extends\s+[^<]*AbstractFactory<\s*([^>\s]+)\s*>/i', $docBlock, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }
}
