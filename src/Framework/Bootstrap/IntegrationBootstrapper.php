<?php

declare(strict_types=1);

namespace Gacela\Framework\Bootstrap;

use Closure;
use Gacela\Framework\Gacela;

use function class_exists;
use function interface_exists;

/**
 * Bootstraps Gacela inside a host framework: the root directory, the cache
 * settings, and the host services a Factory needs. Both bridges use it.
 *
 * The host is reached through a closure rather than a PSR-11 container, so an
 * integration whose lookup is not a container can use it too.
 *
 * @psalm-type BootstrapOptions = array{cache_dir: ?string, file_cache: ?bool, project_namespaces: list<string>}
 */
final class IntegrationBootstrapper
{
    /**
     * @param BootstrapOptions $options
     * @param Closure(string): object $resolveService looks a host service up by its id
     * @param array<string, string> $externalServices gacela key => host service id
     */
    public function __construct(
        private readonly string $appRootDir,
        private readonly array $options,
        private readonly Closure $resolveService,
        private readonly array $externalServices = [],
    ) {
    }

    public function bootstrap(): void
    {
        Gacela::bootstrap($this->appRootDir, function (GacelaConfig $config): void {
            // Without this, a second boot in the same process keeps the previous
            // boot's locator and container.
            $config->resetInMemoryCache();

            $this->applyOptions($config);
            $this->applyExternalServices($config);
        });
    }

    private function applyOptions(GacelaConfig $config): void
    {
        if ($this->options['file_cache'] !== null) {
            $config->setFileCache($this->options['file_cache'], $this->options['cache_dir']);
        } elseif ($this->options['cache_dir'] !== null) {
            $config->enableFileCache($this->options['cache_dir']);
        }

        if ($this->options['project_namespaces'] !== []) {
            $config->setProjectNamespaces($this->options['project_namespaces']);
        }
    }

    /**
     * Every listed service becomes an external service, for `getExternalService()`
     * in the project's `gacela.php`. A key that names a type also becomes a
     * binding, so `LoggerInterface::class => 'monolog.logger'` can be autowired.
     *
     * Both take a closure, so configuring a host service does not construct it.
     */
    private function applyExternalServices(GacelaConfig $config): void
    {
        foreach ($this->externalServices as $key => $serviceId) {
            $factory = fn (): object => ($this->resolveService)($serviceId);

            $config->addExternalService($key, $factory);

            if (class_exists($key) || interface_exists($key, false)) {
                $config->addBinding($key, $factory);
            }
        }
    }
}
