<?php

declare(strict_types=1);

namespace Gacela\LaravelBridge;

use Gacela\Console\Infrastructure\Command\CacheClearCommand;
use Gacela\Console\Infrastructure\Command\CacheWarmCommand;
use Gacela\Console\Infrastructure\Command\CommandCatalog;
use Gacela\Framework\Gacela;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Override;
use Symfony\Component\Console\Command\Command;

/**
 * Gacela inside a Laravel application. It bootstraps Gacela when the application
 * boots, maps Laravel services into it, registers the artisan commands, and warms
 * the caches with `artisan optimize`. `#[Inject]` on Laravel-resolved services is
 * honored through {@see GacelaInjectListener} and {@see Attribute\Inject}.
 *
 * ```php
 * // bootstrap/providers.php
 * return [
 *     Gacela\LaravelBridge\GacelaServiceProvider::class,
 * ];
 * ```
 */
final class GacelaServiceProvider extends ServiceProvider
{
    /**
     * Octane's events around each request. Named rather than imported, so the
     * bridge needs no dependency on Octane.
     */
    public const OCTANE_REQUEST_RECEIVED = 'Laravel\\Octane\\Events\\RequestReceived';

    public const OCTANE_REQUEST_TERMINATED = 'Laravel\\Octane\\Events\\RequestTerminated';

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(Configuration::DEFAULTS_FILE, 'gacela');
    }

    /**
     * Every boot bootstraps again, so the latest application's configuration applies.
     */
    public function boot(): void
    {
        $config = Configuration::validate($this->gacelaConfig());

        if ($this->app->runningInConsole()) {
            $this->publishes([
                Configuration::DEFAULTS_FILE => $this->app->configPath('gacela.php'),
            ], 'gacela-config');
        }

        if (!$config['enabled']) {
            return;
        }

        $appRootDir = $config['app_root_dir'] ?? $this->app->basePath();

        (new GacelaBootstrapper(
            $appRootDir,
            [
                'cache_dir' => $config['cache_dir'],
                'file_cache' => $config['file_cache'],
                'project_namespaces' => $config['project_namespaces'],
            ],
            $this->app,
            $config['external_services'],
        ))->bootstrap();

        GacelaInjectListener::register($this->app);
        $this->resetRequestStateAfterEachOctaneRequest();

        // Also gated on the console: names() constructs every command to read
        // its name, a price no web request should pay.
        if ($config['register_commands'] && $this->app->runningInConsole()) {
            $this->registerGacelaCommands($config['command_prefix'], $appRootDir);
        }
    }

    /**
     * Octane keeps the application, and Gacela with it, between requests: this drops
     * what one request built and keeps the warm caches.
     *
     * At both ends, because Octane skips `RequestTerminated` when a request throws out
     * of its gateway. A second reset costs nothing.
     */
    private function resetRequestStateAfterEachOctaneRequest(): void
    {
        // Laravel binds the dispatcher under this contract; a bare container may not.
        if (!$this->app->bound(Dispatcher::class)) {
            return;
        }

        $this->app->make(Dispatcher::class)->listen(
            [self::OCTANE_REQUEST_RECEIVED, self::OCTANE_REQUEST_TERMINATED],
            static function (): void {
                Gacela::resetRequestState();
            },
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function gacelaConfig(): array
    {
        /** @var Repository $repository */
        $repository = $this->app->make('config');

        return (array)$repository->get('gacela', []);
    }

    /**
     * The names carry a prefix, because artisan owns `make:*`. Each class is bound as
     * a singleton that builds the renamed command.
     *
     * `optimize` is hooked in here, or it would call a command that is not
     * registered.
     */
    private function registerGacelaCommands(string $prefix, string $appRootDir): void
    {
        $names = GacelaCommands::names();

        foreach ($names as $class => $name) {
            $prefixed = $prefix . $name;
            $this->app->singleton($class, static function () use ($class, $prefixed, $appRootDir): Command {
                $command = CommandCatalog::instance($class, $appRootDir);
                $command->setName($prefixed);

                return $command;
            });
        }

        $this->commands(array_keys($names));

        $this->optimizes(
            optimize: $prefix . $names[CacheWarmCommand::class],
            clear: $prefix . $names[CacheClearCommand::class],
            key: 'gacela',
        );
    }
}
