<?php

declare(strict_types=1);

namespace Gacela\Framework\Config\GacelaFileConfig\Factory;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Bootstrap\SetupGacela;
use Gacela\Framework\Bootstrap\SetupGacelaInterface;
use Gacela\Framework\Config\FileIoInterface;
use Gacela\Framework\Config\GacelaConfigFileFactoryInterface;
use Gacela\Framework\Config\GacelaFileConfig\GacelaConfigFileInterface;
use RuntimeException;

use function get_debug_type;
use function is_callable;
use function sprintf;

/**
 * The one reader of a file that returns a `callable(GacelaConfig)`: a project's
 * `gacela.php`, its `gacela-{APP_ENV}.php`, and the config an installed package
 * declares.
 *
 * `createGacelaFileConfig()` merges into the bootstrap setup, so use one
 * instance per file and call it once.
 */
final class GacelaConfigUsingGacelaPhpFileFactory implements GacelaConfigFileFactoryInterface
{
    private bool $wasRead = false;

    private ?SetupGacela $setup = null;

    /** What the file returned when it was not a callable, for the message below. */
    private mixed $returned = null;

    public function __construct(
        private readonly string $gacelaPhpPath,
        private readonly SetupGacelaInterface $bootstrapSetup,
        private readonly FileIoInterface $fileIo,
    ) {
    }

    /**
     * The setup this file declares, or null when the file does not return a
     * `callable(GacelaConfig)`.
     *
     * Memoized, because package discovery reads `dontDiscover()` from it first and
     * the file must not run twice. Null is fatal for a project's own file, but not
     * for a package's: that must not stop the application from booting.
     */
    public function createSetup(): ?SetupGacela
    {
        if (!$this->wasRead) {
            $this->wasRead = true;

            $gacelaConfig = $this->createGacelaConfig();

            $this->setup = $gacelaConfig instanceof GacelaConfig
                ? SetupGacela::fromGacelaConfig($gacelaConfig)
                : null;
        }

        return $this->setup;
    }

    public function createGacelaFileConfig(): GacelaConfigFileInterface
    {
        $projectSetupGacela = $this->createSetup();

        if (!$projectSetupGacela instanceof SetupGacela) {
            // Name the file, which may be `gacela-{APP_ENV}.php`, and what it
            // returned: `include` yields 1 for a file without a return.
            throw new RuntimeException(sprintf(
                'The file "%s" must return a `callable(GacelaConfig)`, it returned %s.',
                $this->gacelaPhpPath,
                get_debug_type($this->returned),
            ));
        }

        $this->bootstrapSetup->merge($projectSetupGacela);

        return GacelaConfigFileAssembler::assemble(
            $projectSetupGacela,
            $this->bootstrapSetup->externalServices(),
        );
    }

    private function createGacelaConfig(): ?GacelaConfig
    {
        $gacelaConfig = new GacelaConfig($this->bootstrapSetup->externalServices());

        /** @var callable(GacelaConfig):void|null $configFn */
        $configFn = $this->fileIo->include($this->gacelaPhpPath);

        if (!is_callable($configFn)) {
            $this->returned = $configFn;

            return null;
        }

        $configFn($gacelaConfig);

        return $gacelaConfig;
    }
}
