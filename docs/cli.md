# CLI commands

The Gacela console needs `symfony/console`: `composer require symfony/console`. The binary is `vendor/bin/gacela`, or `<vendor-dir>/bin/gacela` when `config.vendor-dir` is set.

```bash
vendor/bin/gacela               # list every command
vendor/bin/gacela help doctor   # options for one command
```

Press Tab to complete command names, module names, provided ids, config keys, pillar kinds and templates. `vendor/bin/gacela completion --help` prints the setup for your shell. For the current Bash session:

```bash
eval "$(vendor/bin/gacela completion bash)"
```

Commands run in the Composer project root: the one recorded by Composer's binary proxy, or else the nearest directory with `vendor/autoload.php`. `gacela.php` is optional. `doctor` prints the root it used in its text output.

## Scaffolding

| Command | What it does |
|---|---|
| `init` | Creates the optional `gacela.php` and the `config/app.php` it declares. `--force` regenerates `gacela.php` and never touches your config |
| `agents:install` | Points the project's `AGENTS.md`, and its `CLAUDE.md` when there is one, at the guide Gacela ships for coding agents. See [coding agents](coding-agents.md) |
| `make:module App/Blog` | Generates a module. `--template=basic\|service\|minimal`, `--minimal`, `--with-tests` (service template only), `--short-name`, `--force` to replace existing files, `--dry-run` to preview |
| `make:file App/Blog Facade Factory` | Generates named files in an existing module: the four pillars, plus any kind the project declared. `--short-name`, `--force` to replace existing files, `--dry-run` to preview |
| `stubs:publish` | Copies the scaffolder's templates into the project, for you to change. `--template=basic\|service`, `--force`, `--dry-run` |

`make:module` and `make:file` write to the directory your `composer.json` psr-4 maps the namespace to, whichever directory you run them from. The path takes `/` or `\`: `make:module App/Blog` and `make:module 'App\Blog'` are the same.

`--dry-run` names the files the real run would write, and refuses where the real run refuses.

### Your own stubs

`stubs:publish` copies the templates to `stubs/gacela/`, or to the directory set with `GacelaConfig::setStubsDir()`:

```bash
vendor/bin/gacela stubs:publish                    # every stub
vendor/bin/gacela stubs:publish --template=basic   # one template set
vendor/bin/gacela stubs:publish --force            # replace ones already published
vendor/bin/gacela stubs:publish --dry-run          # say what it would write, write nothing
```

Each generated file uses your stub when there is one and the built-in template when there is not, so publish only the ones you change.

Every stub replaces `$NAMESPACE$`, `$MODULE_NAME$` and `$CLASS_NAME$`. `doctor` reports a stub that lost `$NAMESPACE$` or `$CLASS_NAME$`, and one whose file name the scaffolder does not read.

### Generating a kind you declared

`make:file` also generates a kind declared with [`addResolvableType()`](getting-a-dependency.md#resolve-a-kind-of-my-own):

```bash
vendor/bin/gacela make:file App/Wallet Exporter   # generates App/Wallet/WalletExporter.php
```

You write the stub for it: `stubs/gacela/exporter-maker.txt`, the kind's name in lower case with hyphens. Without it, `make:file` names the path it looked for. `make:module` generates the four pillars only.

## Inspecting a project

| Command | What it does |
|---|---|
| `list:modules` | Lists every module. `--detailed` for one block per module; `--json` for the whole inventory. Text output names configured paths that are not directories |
| `debug:modules` | Whether the container can build every pillar. `--detail` for every parameter, not only the unresolvable ones; `--check` exits non-zero when one cannot be built; `--json` |
| `debug:module App/Blog` | One module: its directory, resolved classes, Facade methods with their signatures, `#[Provides]` ids, [public API](module-boundaries.md#what-a-module-exports), container bindings, dependency tree. `--tree` for only the tree; `--json`. A part of a name shows every match |
| `debug:provides ID` | Which Provider declares an id with `#[Provides]`. The argument narrows to ids containing it; `--json` |
| `debug:config` | The merged configuration, each key marked `declared`, `undeclared` or `missing` against the [schema](config-schema.md). `--json` (or `--format=json`) keeps the types of the values |
| `debug:container` | Your bindings and plugins. A class argument (or `--tree`) draws its dependency tree; `--stats` adds each [installed package that contributed configuration](packages.md) and what it declared; `--json` |
| `debug:dependencies Foo::class` | A class's constructor parameters and whether the container can supply each. `--tree` walks the whole graph and marks every node `binding`, `instance`, `autowired` or `unresolvable`; `--json` |
| `debug:graph` | The module dependency graph, or what one module uses and who uses it. `--format=text\|mermaid\|graphviz\|json` (`--json` for the last), `--check` to fail on cycles, `--compare-to` to write a markdown diff. `--allowed-cycles` and `--rules` need `--check`; `--compare-to` works with none of these |
| `debug:events` | Every [event](events.md), what listens to it, and whether it is on the class-resolution hot path. The argument narrows to class names containing it; `--listened` to events with a listener; `--json` |
| `debug:plugins` | Plugin stack members, tagged ids and `#[AsListener]` methods, in reading order, with where each was declared. Ids that a Provider tags at runtime are not listed. A `#[Plugin]` for a stack nobody declared is listed as never read. `--json` |
| `migrate:service-map` | Writes the `#[ServiceMap]` attribute wherever a pillar accessor relies on its `@method` docblock, which 3.0 stops reading. Needs `nikic/php-parser` 5 as a dev dependency. The argument narrows to paths containing it; `--dry-run` writes nothing. It adds only the attribute and its import, and running it twice changes nothing. A file it cannot read, parse or edit is named with the reason |

Two of these are built for CI: `debug:graph --check` fails on a dependency cycle (see [module boundaries](module-boundaries.md)), and `debug:modules --check` fails on a pillar the container cannot build. Add `--json` to learn which module and which parameter.

`debug:modules --check` fails on an unbound interface, a scalar with no default, a missing type hint and a type that does not exist. It does not look into union and intersection types: it lists them as unresolvable, prints how many there are, and does not fail. In `--json`, `faults` counts what fails the check and `unresolvable` counts everything.

### Where these commands look for modules

They walk the project for `.php` files, load each one, and keep the classes that extend `AbstractFacade`. Hidden directories, `vendor/` and `node_modules/` are skipped, nothing else.

Set the directories that hold your modules to make this faster:

```php
// gacela.php
return static function (GacelaConfig $config): void {
    $config->setAppModulePaths(['src']);
};
```

On this repository it takes discovery from about 220 ms to 157 ms. A project with a large `var/` or `public/` gains more.

Paths are relative to the app root. A Facade outside them is not found, and nothing reports it, so list every directory that holds modules.

Only the CLI and `cache:warm` do this walk. A request never does.

## Validating

| Command | What it does |
|---|---|
| `doctor` | Checks the environment, the wiring, the [config schema](config-schema.md) and each package's `composer.json`. The argument restricts module checks to a namespace; `--strict` exits non-zero on warnings too; `--only-problems` prints only the checks that found something; `--format=json` (or `--json`) |
| `validate:config` | Checks the configuration for errors and bad practice, and against the [declared schema](config-schema.md). `--strict` exits non-zero on warnings too; `--json` (or `--format=json`) |

Every command that can print JSON accepts `--json`. An unknown `--format` or `--sort` value is refused with a non-zero exit and the list of valid ones.

In JSON, `debug:modules`, `debug:dependencies` and `debug:container` share one format. A parameter has `name` (without its `$`), `type`, `status`, `detail` and `resolvable`. A tree node has `class`, `parameter`, `status`, `repeated` and `children`.

### What `doctor` checks

Every run names its scope: the paths it walked (`Scanned: src`), configured paths that are not directories (`Not scanned, not a directory:`), and the filter with how many modules it matched. In JSON these are `scanned`, `unscanned`, `filter` and `modules`. Look there first when a check says "no modules discovered".

`doctor` also runs the checks you register with `GacelaConfig::addHealthCheck()`: see [module health checks](module-health-checks.md).

Nine of the built-in checks report the same kind of fault: **configuration you declared that has no effect**.

- **event listeners**: a `registerSpecificListener()` target that is not a type, such as a typo or a moved class. A parent class or an interface is a valid target. Also reports listeners registered while `disableEventListeners()` is in effect, since none of them runs.
- **config sources**: an `addAppConfig()` path that matches no file. Only the base path is reported; environment files such as `config/app-prod.php` may be absent.
- **module paths**: a `setAppModulePaths()` entry that is not a directory. All module checks skip it.
- **cache directory**: caching is on but the directory cannot be written, or a write failed in this process. The application works, but every request pays the cold cost. `doctor` does not create the directory.
- **duplicate provided ids**: one `#[Provides]` id declared twice on the same Provider. The last one wins. The same id in two modules is fine: each has its own container.
- **unusable `#[Provides]`**: the attribute on a private or protected method (nothing is registered), on a method with a required parameter (`ArgumentCountError` when the id is read), or on one returning `void` or `never` (the id answers `null`).
- **service extensions**: an `extendService()` id that no Provider `set()`s, or an `extendProviderService()` id that the named Provider does not register. Ids from `bind()` or `singleton()` are not extended. Also reports an extended id that `addLazy()` or `addFactory()` registers and a Provider `set()`s: that module gets its value unextended. See [which registration wins](container-configuration.md#which-registration-wins).
- **discovered packages**: a `dontDiscover()` entry that refuses nothing, because the package declares no config or because the entry is in `gacela-{APP_ENV}.php`, which is read after the packages. Also a declared config file that is missing or does not return a `callable(GacelaConfig)`; the bootstrap skips those. See [packages](packages.md).
- **tagged services**: a `tag()` id that nothing registers and that is not a class. `tagged()` gives `null` for it.

The other checks that need an explanation:

**Config environment layers** lists the files your base path matched but the base layer [does not read](getting-started.md#the-base-layer-excludes-the-environment-files), such as `config/app-prod.php`, and when each is read. It always passes. If a file is there by mistake (`config/app-extra.php` that is not an environment), rename it or give it its own `addAppConfig()`.

**Undiscovered facades** reports a file named like a Facade (`Blog/BlogFacade.php`, or `Blog/Facade.php` with `--short-name`) that gave no module. Either PHP cannot load the class, and the PHP error is shown, or the class does not extend `AbstractFacade`. It is a warning, because the name may be a coincidence. A syntax error is an error, except in test namespaces: `autoload-dev`, or a `Test`, `Tests`, `Fixtures` or `Benchmark` segment.

**Unresolved pillar files** does the same for a Factory, Provider or Config file whose class did not resolve. It names what was thrown: the class did not load, or its constructor needs something the container cannot supply.

**Cacheable storage** warns about `#[Cacheable]` methods on the default storage, which ends with the process. Under PHP-FPM they are computed again on every request. Set a shared backend with [`CacheableConfig::setStorage()`](cacheable-methods.md#pluggable-storage-backend). For a CLI batch or a queue worker the default is right.

**Bindings** checks what `addBinding()` names:

- Not a class, or one that cannot be loaded: an error. Often a `use` line is missing in `gacela.php`. For an interface or another id, use `addAlias()`.
- A class that does not implement the interface: a warning.
- A binding that is never read because `addLazy()`, `addFactory()`, `addAlias()` or a definitions file answers the id: no error.
- A class that only the host application can load: bind a closure, `addBinding('db', static fn (): LegacyDb => new LegacyDb())`.

**Plugin stacks** and **handler registries** check that every registered class exists and implements its contract. Without them, a wrong class shows up only when a request reads that stack or that key.

**Plugin, tag and listener attributes** checks the same for `#[Plugin]` classes. A `#[Plugin]` for a contract without a stack in `gacela.php` is an error, since nothing reads it. It warns when `#[Plugin]`, `#[Tag]` or `#[AsListener]` members are found by scanning outside `APP_ENV=dev|local|test`: run `cache:warm --attributes`.

## Production

| Command | What it does |
|---|---|
| `cache:warm` | Resolves every module class and fills the on-disk caches. `--clear` first, `--attributes` to scan `#[ServiceMap]` and store the `#[Plugin]`, `#[Tag]` and `#[AsListener]` members |
| `cache:clear` | Removes every Gacela cache file |
| `dto:generate` | Writes the classes declared with `declareDtoSchema()`. Files it did not generate are left alone unless `--force`. `--dry-run` writes nothing; `--check` does the same and exits non-zero when a class is stale. See [DTO schema](dto-schema.md) |
| `ide:meta` | Writes editor metadata that types `getProvidedDependency()`. `--dry-run` writes nothing. See [IDE metadata](static-analysis.md#ide-metadata) |
| `profile:report` | Performance report from the [Profiler](profiling.md). `--format=table\|json\|summary` (`--json` for the second), `--sort=duration\|memory\|operation` |

`cache:warm` writes only when the file cache is on; otherwise it warns and exits with 0. Both cache commands exit with 1 and name the files they could not write or remove. For the deploy sequence, see [production performance](production-performance.md).
