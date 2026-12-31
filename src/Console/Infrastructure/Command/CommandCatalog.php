<?php

declare(strict_types=1);

namespace Gacela\Console\Infrastructure\Command;

use Symfony\Component\Console\Command\Command;

use function array_map;
use function in_array;

/**
 * Every command Gacela ships, for `vendor/bin/gacela` and both bridges. Tests
 * compare it with the command directory, so a new command cannot be forgotten.
 *
 * @internal
 */
final class CommandCatalog
{
    /** @var list<class-string<Command>> */
    private const CLASSES = [
        MakeFileCommand::class,
        MakeModuleCommand::class,
        ListModulesCommand::class,
        MigrateServiceMapCommand::class,
        DebugConfigCommand::class,
        DebugContainerCommand::class,
        DebugDependenciesCommand::class,
        DebugEventsCommand::class,
        DebugGraphCommand::class,
        DebugModuleCommand::class,
        DebugModulesCommand::class,
        DebugPluginsCommand::class,
        DebugProvidesCommand::class,
        CacheWarmCommand::class,
        CacheClearCommand::class,
        ValidateConfigCommand::class,
        ProfileReportCommand::class,
        DoctorCommand::class,
        InitCommand::class,
        DtoGenerateCommand::class,
        IdeMetaCommand::class,
        StubsPublishCommand::class,
        AgentsInstallCommand::class,
    ];

    /** The commands that write into the project root, so are given it. */
    private const TAKING_APP_ROOT_DIR = [
        InitCommand::class,
        AgentsInstallCommand::class,
    ];

    /**
     * @return list<class-string<Command>>
     */
    public static function classes(): array
    {
        return self::CLASSES;
    }

    /**
     * One instance of each. Constructing a command only runs its `configure()`,
     * without a bootstrap or file access, so this is safe while a framework container
     * is still being built.
     *
     * @return list<Command>
     */
    public static function instances(string $appRootDir): array
    {
        return array_map(
            static fn (string $class): Command => self::instance($class, $appRootDir),
            self::CLASSES,
        );
    }

    /**
     * @param class-string<Command> $class
     */
    public static function instance(string $class, string $appRootDir): Command
    {
        return self::takesAppRootDir($class) ? new $class($appRootDir) : new $class();
    }

    /**
     * Whether the command writes into the project root and takes it as a constructor
     * argument. The bridges, which register commands their own way, ask it too.
     *
     * @param class-string<Command> $class
     */
    public static function takesAppRootDir(string $class): bool
    {
        return in_array($class, self::TAKING_APP_ROOT_DIR, true);
    }
}
