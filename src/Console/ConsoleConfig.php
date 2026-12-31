<?php

declare(strict_types=1);

namespace Gacela\Console;

use Gacela\Console\Domain\ConsoleException;
use Gacela\Framework\AbstractConfig;
use JsonException;

use function is_array;
use function sprintf;

/**
 * Composer accepts a directory or a list of them as a psr-4 target.
 *
 * @psalm-type ComposerJsonContent = array{
 *     autoload?: array{"psr-4"?: array<string,string|list<string>>},
 *     autoload-dev?: array{"psr-4"?: array<string,string|list<string>>},
 * }
 */
final class ConsoleConfig extends AbstractConfig
{
    public function getFacadeMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('facade-maker.txt');
    }

    public function getFactoryMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('factory-maker.txt');
    }

    public function getConfigMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('config-maker.txt');
    }

    public function getProviderMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('provider-maker.txt');
    }

    public function getMinimalFactoryMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('minimal/factory-maker.txt');
    }

    public function getServiceFacadeMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('service/facade-maker.txt');
    }

    public function getServiceFactoryMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('service/factory-maker.txt');
    }

    public function getServiceMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('service/service-maker.txt');
    }

    public function getServiceFacadeTestMakerTemplate(): string
    {
        return $this->getCommandTemplateContent('service/facade-test-maker.txt');
    }

    /**
     * @throws ConsoleException
     *
     * @return ComposerJsonContent
     */
    public function getComposerJsonContentAsArray(): array
    {
        $filename = $this->getAppRootDir() . '/composer.json';
        if (!file_exists($filename)) {
            throw ConsoleException::composerJsonNotFound();
        }

        $content = @file_get_contents($filename);
        if ($content === false) {
            throw ConsoleException::composerJsonNotUsable('it cannot be read.');
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode(json: $content, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw ConsoleException::composerJsonNotUsable('it is not valid JSON: ' . $jsonException->getMessage(), $jsonException);
        }

        if (!is_array($decoded)) {
            throw ConsoleException::composerJsonNotUsable('it is not a JSON object.');
        }

        foreach (['autoload', 'autoload-dev'] as $section) {
            /** @var mixed $autoload */
            $autoload = $decoded[$section] ?? [];
            if (!is_array($autoload) || !is_array($autoload['psr-4'] ?? [])) {
                throw ConsoleException::composerJsonNotUsable(sprintf('"%s" does not map namespaces to directories under "psr-4".', $section));
            }
        }

        /** @var ComposerJsonContent $decoded */
        return $decoded;
    }

    private function getCommandTemplateContent(string $filename): string
    {
        /** @var string $content */
        $content = file_get_contents(__DIR__ . '/Infrastructure/Template/Command/' . $filename);

        return $content;
    }
}
