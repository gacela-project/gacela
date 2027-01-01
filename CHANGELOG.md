# Changelog

## Unreleased

## [2.13.0](https://github.com/gacela-project/gacela/compare/2.12.0...2.13.0) - 2027-01-01

### Added

- An opt-in rule for PHPStan and Psalm finds a `#[ServiceMap]` accessor that its class never calls: [`gacela.serviceMapUnused`](docs/static-analysis.md#finding-accessors-nobody-calls)

### Changed

This can fail a build that passed:

- PHPStan and Psalm type `getProvidedDependency(Provider::SOME_ID)` as what the `#[Provides]` method of that id returns. It was `mixed`, so a wrong call on it went unseen, and a correct one was an error at the strictest level. An `assert()` or a `@var` you wrote for it may now be reported as unnecessary: remove it

### Fixed

- `getProvidedDependency()` gives the same object every time for a service with `__invoke()` or a closure. From the second call on, it gave the result of calling it. Gacela now requires `gacela-project/container` 2.3.3, which has the fix ([#1203](https://github.com/gacela-project/gacela/issues/1203))
- The [Psalm setup](docs/static-analysis.md#psalm) no longer tells you to suppress `InvalidArgument` for all of `src`, which hid real mistakes, nor to include `psalm-gacela.xml`. The plugin alone is enough
- The Provider from `make:module` has the `#[Override]` that Psalm asks for at its strictest level, and the docs reach another module with `getLocator()->getRequired()`, which never returns null. Following them gave an error in PHPStan and Psalm

## [2.12.0](https://github.com/gacela-project/gacela/compare/2.11.0...2.12.0) - 2027-01-01

### Added

- Laravel 13 support in the Laravel bridge, next to 11 and 12
- `debug:module` shows the module's directory and its Facade methods with their signatures. In `--json` they are `path` and `facadeMethods`

### Changed

This can fail a build that passed:

- The Psalm plugin types `getProvidedDependency()` as every class its key can name, as PHPStan does. It used only the first, so Psalm can now report a method that another one does not have

### Deprecated

These still work in 2.x. [UPGRADE](UPGRADE.md#deprecated-in-212-removed-in-30) says what to do before 3.0:

- `Container::getStats()`. Use `stats()`, which returns the same counters as a typed object
- `getConfig()` on a class whose docblock names no Config. 3.0 throws
- Cache files of older versions, such as `FileCache` entries written by 2.8.0 or older. 3.0 does not read or clear them
- `new CacheWarmedEvent()` without its third argument, `$skippedCount`

### Fixed

#### Commands that hid or misreported an error

- `migrate:service-map` names each file it left alone and why. It said "Nothing to migrate"
- `make:module` and `make:file` explain what is wrong with an invalid `composer.json` or its `psr-4` map. They crashed
- `make:module --minimal` and `stubs:publish` stop when a Provider that replaces the templates leaves one out. They wrote an empty file
- `cache:warm` says which Factory, Config or Provider could not be built, and why. The exit code does not change
- `debug:graph --compare-to` names the file when its JSON is not a module graph. It crashed
- `debug:dependencies` says when it cannot read a file. It said that the file declares no class

#### Service resolution

- The error for an accessor with no declared class shows the `#[ServiceMap]` to add. It also recommended the `@method` docblock that 3.0 stops reading, and its link was dead
- `getFactory()` and `getConfig()` no longer warn about a `@method` tag that the class does not have. When no Config is named, `getConfig()` says so

## [2.11.0](https://github.com/gacela-project/gacela/compare/2.10.0...2.11.0) - 2026-12-24

### Added

- One PHPStan setting checks that modules reach each other only through their Facade: `rootNamespace` under `parameters.gacelaModules`. With `rulesFile` it also checks your [declared rules](docs/module-boundaries.md#phpstan). It replaces three blocks under `services:`, which still work

### Changed

This can fail a build that passed:

- The opt-in cross-module rules also report a property of another module's object, read or written, such as `$this->invoice->total`. They saw only method calls. Read the value through the module's Facade, or mark the class with `#[PublicApi]`. The same goes for `$status->value` on another module's enum. To keep it off for now, ignore `gacela.crossModulePropertyAccess` in PHPStan or suppress `GacelaCrossModulePropertyAccess` in Psalm

### Fixed

- `debug:module Billing` shows the module `Billing`. It also printed `BillingExport` and every module below `Billing`. A part of a name still shows every match. A slash or backslash at the start is accepted, and `--tree` prints the module's full name
- `debug:container` works when an id is a numeric string, as in `addFactory('404', ...)`. It stopped with a `TypeError`. Gacela now requires `gacela-project/container` 2.3.2, which has the fix

## [2.10.0](https://github.com/gacela-project/gacela/compare/2.9.0...2.10.0) - 2026-12-23

### Added

- `agents:install` also writes its block into a `CLAUDE.md`, `.claude/CLAUDE.md` or `CLAUDE.local.md` that exists, because Claude Code reads those instead of `AGENTS.md`. The next run updates the block in `AGENTS.md`
- `debug:graph <module>` shows what a module uses and who uses it. It matched the module alone and showed no dependency
- `debug:provides` suggests the closest ids for one it cannot find, and Tab completes ids, except class names with a namespace
- `make:module` and `make:file` say when the new class needs `composer dump-autoload`. `make:module --with-tests` says when a plain `phpunit` leaves out the new test

### Changed

These can change a result or fail a build that passed:

- `gacela.php` has the last word over installed packages. When `Gacela::bootstrap()` got no closure, as in every `vendor/bin/gacela` command, the package won, and its plugins, tags and listeners came after yours. They come first now
- An interface can have both an implementation and a plugin stack: `get()` and `extendService()` mean the implementation, `getPluginStack()` the stack. One hid the other. To replace a stack, pass a `PluginStack` object to `Container::set()`. An `addLazy()` closure that returns one no longer does it
- With a bootstrap closure, `resetInMemoryCache()` in `gacela.php` also drops a `Gacela::addGlobal()` made in that file or in the closure
- `doctor` exits with 1 for a binding to a class that does not exist. If only your host application loads that class, and not Composer, bind a closure
- `doctor` and `cache:warm` exit with 1 for a Facade with a syntax error, except in the namespaces of tests
- `debug:graph <module> --check` fails on a cycle that the module is in, and on a name that matches no module. Both passed. It also accepts `--rules`. Write a `--compare-to` baseline again if you made it with a module name
- The opt-in cross-module rules also report `new`, static calls and constants of another module in a trait. Under PHPStan they also report calls on `?Ledger` or `Ledger|false`, and first-class callables such as `$ledger->total(...)`

### Performance

- Without the file cache, a bootstrap takes 0.2 ms instead of 2 ms in a project with 138 packages. It decodes `vendor/composer/installed.json` only when a package configures Gacela
- With the file cache on and a `gacela-{APP_ENV}.php` file, a request takes about 1.7 ms less when no package configures Gacela. 2.9.0 had added that time
- `doctor` and `debug:graph` take about 15% less time in a project of 200 modules

### Fixed

#### Bootstrap and configuration

- A second `dontDiscover()` in one file adds to the first. It replaced it, so the code of a refused package ran. The same goes for a second `addHandlerRegistry()` for one registry
- A class added twice to a plugin stack appears once
- With a bootstrap closure, the namespaces in `gacela.php` are searched before those of a package. They came after
- With a bootstrap closure and `resetInMemoryCache()` in `gacela.php`, the closure, `gacela.php` and the package files run once. They ran twice
- A package can read a service that `gacela.php` declares with `addExternalService()`. That stopped the bootstrap
- A second bootstrap in one process reads files added to `config/` since the first
- The error for a missing config key names the Config of the module and how to list the loaded keys
- After a bootstrap in the wrong directory, such as `public/`, the errors for a missing config key, plugin stack or dependency name it and the directory that has `gacela.php`

#### Caching

- `cached($callback, __METHOD__)` in a `#[Cacheable]` method keeps one result per argument. Every call got the first result, so user 2 got user 1. In a helper or a closure, or with an argument that cannot be serialized, pass the arguments yourself: `cached($callback, __METHOD__, [$id])`
- With the file cache on, an object as a default value in a constructor, such as `Money $price = new Money(5)`, no longer stops every process after the first. Gacela now requires `gacela-project/container` 2.3.1, which has the fix
- A cache directory removed while the process runs is created again. Every later write was lost
- `FileCache::commitBatch()` writes an entry with a numeric key. It stopped there and lost the entries after it
- `cache:warm --clear` writes the class-name cache on every run. Every second run removed it and exited with 1 ([#1137](https://github.com/gacela-project/gacela/issues/1137))
- `cache:warm` advises `enableFileCache()` only when the file cache is off, and its "Memory used" shows the peak

#### Container and service resolution

- `getProvidedDependency()` gives a notice for a binding to something that is not a class, most often a forgotten `use`. It returned `null` without one. For an interface that nothing provides, the notice shows the `addBinding()` line to add
- `extendProviderService()` works when the application registers the same id too. The module stopped with "belongs to a parent container"
- `extendService()` works on a string or a number that a Provider sets. It failed with "The passed instance is not extendable"
- An id in `gacela.php` can be a numeric string, as in `addLazy('404', ...)`. The bootstrap stopped with a `TypeError`. `loadDefinitions()` and `debug:container` still do not accept one
- With the file cache on, a changed class in a `#[ServiceMap]` is used at once. The old one stayed until `cache:clear`
- `Gacela::overrideExistingResolvedClass()` for a module's Config or Factory leaves a plain class such as `PriceConfig` alone
- `doctor` warns about `extendService()` on an id from `addBinding()`, which has no effect, also when a Provider sets the id
- Symfony bridge: with `enabled: false`, a service that uses `#[Inject]` no longer stops the container build. Symfony autowires the parameter

#### CLI and discovery

- `--json` output stays valid when the project raises a PHP notice or deprecation: `vendor/bin/gacela` shows it on the error output. When `gacela.php` or a config file does not load, `--json` answers with the error and its place
- A file whose class has another name, such as a Facade, a Factory or an event after a rename, no longer stops `list:modules`, `doctor` and other commands with "Cannot redeclare class"
- `cache:warm` names a Facade that stops with a PHP error, with its line. So do `list:modules`, `debug:modules` and `debug:graph` when they find no module
- `validate:config` names the binding and the file when a class cannot be loaded, and checks the other bindings too
- `debug:graph`, its `--rules` check and `doctor` read the imports of a braced namespace, and one after a comment in a `use` list. They missed both, so a forbidden dependency passed. `function () use (...)` no longer counts as an import
- Commands find a module in a namespace with a letter outside ASCII, such as `App\Über`, and a Facade with keywords in capitals or a comment before `extends`
- `vendor/bin/gacela` and `migrate:service-map` print the install command when `symfony/console` or `nikic/php-parser` is missing

#### Code generation

- `make:module App/Abstract` is refused, unless with `--short-name`. It wrote an `AbstractFacade` that extends itself, which stopped every command that looks for modules
- Without a psr-4 mapping, `make:module` shows the `composer.json` entry to add. A mapping in `autoload-dev` alone is enough now
- `dto:generate` writes a class that loads for a shape named `PublicApi` or `MissingDtoPropertyException`
- `migrate:service-map` writes an attribute that works when `{` is on the line below the namespace, when there is no namespace, and beside another class named `ServiceMap`. It adds no second one when `method` is a constant

#### Static analysis

- PHPStan 2.1.2 and later notices an edited `module-rules.json` in the directory you run it from. It repeated the old findings until `clear-result-cache`. For another file, [register the watcher](docs/module-boundaries.md)
- The `#[ServiceMap]` migration rule accepts a constant as `method`, and ignores an attribute of that name from another library

#### Testing

- A double of `bootstrapModule()` replaces what the module's own Provider builds, such as `#[Provides(CustomerFacade::class)]` that returns `new CustomerFacade()`. The test ran with the real one
- `bootstrapModule()` accepts a string, a number, a list or `false` as the double of a container id. It refuses `null`, and a class name that does not fit the type it replaces
- `swapModuleConfig()` works after the module was used in the same test
- After `swapModuleFactory()`, `swapModuleConfig()` or `swapModuleProvider()`, the modules keep what the test registered in the application container

## [2.9.0](https://github.com/gacela-project/gacela/compare/2.8.0...2.9.0) - 2026-12-22

### Added

- Typos get a "Did you mean?": module names in `debug:module`, `debug:modules`, `debug:graph`, `list:modules` and `doctor`, keys in `debug:config`, and paths in `make:module` and `make:file` (`Blog` suggests `App/Blog`)
- Tab completes module names, config keys, pillar kinds and templates. `vendor/bin/gacela completion --help` shows how to enable it

### Changed

- The file cache is in `{appRoot}/.gacela/cache` by default. It was in the shared system temp directory ([#1029](https://github.com/gacela-project/gacela/issues/1029))
- Gacela ignores a cache file that is a symlink, belongs to another user, or that another user could change. New cache files use mode `0600`. A failed write dispatches `CacheWriteFailedEvent` and shows in `doctor` ([#1029](https://github.com/gacela-project/gacela/issues/1029))
- `Gacela::get()` and `getRequired()` throw `GacelaNotBootstrappedException` before bootstrap, as `container()` does ([#976](https://github.com/gacela-project/gacela/issues/976))
- The opt-in cross-module rules also check `extends`, `implements`, trait use, attributes, `instanceof` and `catch`, so existing code may get new findings ([#1045](https://github.com/gacela-project/gacela/issues/1045))
- `doctor` and health reports mark a check that cannot be built or named as unhealthy and go on. They used to stop ([#1013](https://github.com/gacela-project/gacela/issues/1013)). A failed check reports the exception class and message, without file or line ([#1014](https://github.com/gacela-project/gacela/issues/1014))
- `doctor` says when the optional `gacela.php` is missing and where it looked. The exit code stays the same ([#1028](https://github.com/gacela-project/gacela/issues/1028))
- PHP 8.6 is supported and tested in CI

### Performance

- Module discovery reuses the source it read instead of opening the file again. On a generated project with 2,600 files, `list:modules` opens 2,800 files, down from 4,890

### Deprecated

- `getProvidedDependency()` returning `null` for an id nothing provides, such as a typo. It now raises a notice with the id and close matches, and will throw in 3.0. For an optional dependency, register `null` in the Provider: `$container->set('id', null)`

### Fixed

#### Bootstrap and configuration

- After a second bootstrap, `Gacela::get()` reads the new container. It kept the first one. A plugin that asks for the container gets the application's, where it got an empty one ([#976](https://github.com/gacela-project/gacela/issues/976))
- A trailing separator on the application root no longer runs `gacela.php` twice ([#996](https://github.com/gacela-project/gacela/issues/996))
- `/` and drive roots such as `C:\` work as the application root. Gacela changed them to another directory ([#1066](https://github.com/gacela-project/gacela/issues/1066))
- An application root or cache directory with glob characters, such as `[app]`, loads its config and clears its cache ([#1034](https://github.com/gacela-project/gacela/issues/1034)). `doctor` also checks published templates there ([#1102](https://github.com/gacela-project/gacela/issues/1102))
- Integer keys in config, schemas and handler registries survive a bootstrap closure. The merge renumbered them ([#999](https://github.com/gacela-project/gacela/issues/999))
- A cache directory set in `gacela.php` or `gacela-{APP_ENV}.php` is used when `Gacela::bootstrap()` also gets a closure ([#997](https://github.com/gacela-project/gacela/issues/997))
- Config files for an environment name with a dot, such as `prod.v2`, load in that environment only. Every environment read them ([#1031](https://github.com/gacela-project/gacela/issues/1031))
- `APP_ENV` and dimension values that end in a newline are rejected ([#1037](https://github.com/gacela-project/gacela/issues/1037))
- `addPlugin()` accepts a function name and injects its dependencies. It threw a `TypeError`. A missing or non-callable plugin throws `PluginException` with its name ([#1001](https://github.com/gacela-project/gacela/issues/1001))

#### Events

- `GacelaBootstrapStartedEvent` listeners in `gacela.php` run when `Gacela::bootstrap()` gets a closure. The event fired before that file was read ([#1009](https://github.com/gacela-project/gacela/issues/1009))
- `disableEventListeners()` in `gacela.php` or `gacela-{APP_ENV}.php` works when `Gacela::bootstrap()` gets a closure. It was ignored ([#998](https://github.com/gacela-project/gacela/issues/998))
- Listeners run in the order you declare them, also when some name the event and others its parent or interface ([#970](https://github.com/gacela-project/gacela/issues/970))

#### Caching

- A damaged cache file is rebuilt instead of stopping the application: class names, packages and `FileCache` ([#977](https://github.com/gacela-project/gacela/issues/977)), attribute membership ([#1010](https://github.com/gacela-project/gacela/issues/1010)) and the `ScopedCache` graph ([#1033](https://github.com/gacela-project/gacela/issues/1033))
- `FileCache::clear()` deletes its own entries only. It deleted every PHP file in the directory. New entries start with `gacela-fc-`; existing ones still work ([#979](https://github.com/gacela-project/gacela/issues/979))
- `cache:warm` and `cache:clear` exit 1 and name each file they could not write or remove. They reported success ([#1032](https://github.com/gacela-project/gacela/issues/1032))
- `cache:warm --attributes` writes nothing when the file cache is off, and says so ([#1027](https://github.com/gacela-project/gacela/issues/1027))
- The verified config cache works when a config file has a future timestamp ([#1036](https://github.com/gacela-project/gacela/issues/1036)) or its path has a tab, a newline, `%` or non-ASCII characters ([#1039](https://github.com/gacela-project/gacela/issues/1039))
- A config object that holds a closure is not cached. Its cache file could not be loaded ([#1035](https://github.com/gacela-project/gacela/issues/1035))
- `enableFileCache()` accepts the application root itself. The path was appended to itself ([#1000](https://github.com/gacela-project/gacela/issues/1000))
- `cached()` works inside a closure, with a separate result per argument. It threw an exception ([#1030](https://github.com/gacela-project/gacela/issues/1030))
- A cache lifetime too large for a timestamp means no expiry. It threw a `TypeError` ([#1038](https://github.com/gacela-project/gacela/issues/1038))

#### Container and service resolution

- The error for an unbound interface suggests `$config->addBinding()` in `gacela.php`. It suggested `$container->bind()`, from the container package
- When a module has no Provider, the error names the id you asked `getProvidedDependency()` for
- An alias can point to another alias. A loop fails at bootstrap and names the aliases. Both resolved to `null` ([#1021](https://github.com/gacela-project/gacela/issues/1021))
- A `#[Provides]` method can type its parameter as either `ContainerInterface` ([#1018](https://github.com/gacela-project/gacela/issues/1018))
- A handler registry names a missing handler class and its key. It failed with a `TypeError` ([#1011](https://github.com/gacela-project/gacela/issues/1011))
- A Facade subclass outside its module uses the parent module's Factory ([#1017](https://github.com/gacela-project/gacela/issues/1017))
- A Facade without a namespace finds its Factory ([#1020](https://github.com/gacela-project/gacela/issues/1020))
- `#[ServiceMap]` returns the class it names, also when the name does not follow the module convention ([#1015](https://github.com/gacela-project/gacela/issues/1015))
- Custom services that end in the same declared kind no longer share a cache entry ([#1016](https://github.com/gacela-project/gacela/issues/1016))
- Anonymous globals from two files with the same name, such as `config.php`, no longer overwrite each other. A second instance for one file throws; replace it with `overrideExistingResolvedClass()` ([#978](https://github.com/gacela-project/gacela/issues/978))

#### CLI and discovery

- Messages and help print `vendor/bin/gacela`, the path your project has, instead of `bin/gacela`
- A file that PHP cannot load no longer stops every command. Discovery skips it, and `doctor` shows the error with file and line ([#1026](https://github.com/gacela-project/gacela/issues/1026))
- Discovery finds modules in braced namespaces and in files whose docblock quotes a namespace ([#995](https://github.com/gacela-project/gacela/issues/995)), and below a directory such as `myvendor` ([#1004](https://github.com/gacela-project/gacela/issues/1004))
- JSON output stays valid when a module path is not a directory ([#1023](https://github.com/gacela-project/gacela/issues/1023)) and when `debug:graph` finds no modules ([#1071](https://github.com/gacela-project/gacela/issues/1071))
- `debug:graph --compare-to` refuses `--format` and `--json`. It ignored them and wrote Markdown ([#975](https://github.com/gacela-project/gacela/issues/975))
- `debug:graph` and the package check read imports correctly after a class, and in files with `{$x}` strings, heredocs or traits ([#993](https://github.com/gacela-project/gacela/issues/993))
- The CLI works with a custom Composer `vendor-dir`, inside or outside the project ([#1005](https://github.com/gacela-project/gacela/issues/1005))

#### Code generation

- `make:module` and `make:file` accept `App\Blog` ([#972](https://github.com/gacela-project/gacela/issues/972)), `\App\Blog` ([#1007](https://github.com/gacela-project/gacela/issues/1007)) and namespaces under Composer's fallback `""` prefix ([#1008](https://github.com/gacela-project/gacela/issues/1008))
- `make:module` prints the module name for a module at a psr-4 root. It printed the directory ([#973](https://github.com/gacela-project/gacela/issues/973))
- `make:file` prefers an exact kind name, so declaring `ConfigReader` no longer makes `Config` ambiguous ([#992](https://github.com/gacela-project/gacela/issues/992))
- `dto:generate` overwrites a class it did not generate only with `--force` ([#1022](https://github.com/gacela-project/gacela/issues/1022))
- `dto:generate` refuses reserved class names and a property named `this` ([#1012](https://github.com/gacela-project/gacela/issues/1012)), and a project with psr-0 mappings only ([#1003](https://github.com/gacela-project/gacela/issues/1003)). With several psr-4 directories it uses the first ([#1024](https://github.com/gacela-project/gacela/issues/1024))
- A failed write leaves the original file as it was ([#1002](https://github.com/gacela-project/gacela/issues/1002)). Writing to a symlink updates its target and keeps the link ([#1067](https://github.com/gacela-project/gacela/issues/1067))
- `agents:install` replaces a long block instead of adding a new one on every run ([#1006](https://github.com/gacela-project/gacela/issues/1006))
- `ide:meta` explains how to move a single-file `.phpstorm.meta.php`. It failed with a PHP warning ([#1025](https://github.com/gacela-project/gacela/issues/1025))
- `migrate:service-map` keeps CRLF line endings and skips files with several namespaces ([#994](https://github.com/gacela-project/gacela/issues/994))

#### Static analysis

- The rules no longer crash on a class that fails to load ([#1042](https://github.com/gacela-project/gacela/issues/1042)) or on `$this->cached(...)` ([#1043](https://github.com/gacela-project/gacela/issues/1043))
- Cross-module rules apply when a configured namespace has an extra backslash or another case. They were silently off ([#1041](https://github.com/gacela-project/gacela/issues/1041))
- Two cross-module rules recognise a Facade by its parent class instead of its name ([#971](https://github.com/gacela-project/gacela/issues/971))
- Declared-dependency rules check the parent and interfaces of anonymous classes ([#1046](https://github.com/gacela-project/gacela/issues/1046))
- Psalm rejects unknown module-rule settings and an invalid module depth. It ignored them ([#1047](https://github.com/gacela-project/gacela/issues/1047))
- `#[Cacheable]` rules follow `cached()` through any number of private helpers ([#974](https://github.com/gacela-project/gacela/issues/974)) and ignore attributes from other libraries ([#1049](https://github.com/gacela-project/gacela/issues/1049))
- The `#[ServiceMap]` migration rule ignores `@method` written in prose ([#1050](https://github.com/gacela-project/gacela/issues/1050))
- Psalm no longer assigns a wrong type when `#[ServiceMap]` names its class through another constant ([#1048](https://github.com/gacela-project/gacela/issues/1048))

## [2.8.0](https://github.com/gacela-project/gacela/compare/2.7.1...2.8.0) - 2026-10-04

### Changed

- Requires `gacela-project/container` `^2.3`. Two of its fixes change what a caller can see: a constructor parameter typed as a `singleton()` or `#[Singleton]` service now gets the shared instance in a root container too, and `make()` with parameters throws when a key matches no constructor parameter instead of ignoring it. See the container's [2.3.0 notes](https://github.com/gacela-project/container/releases/tag/2.3.0)

### Performance

- With the file cache on, the constructor plans Gacela's containers make are kept in `gacela-container-plans-{appRootHash}.php`. Under PHP-FPM every request reflected the same constructors again; now a process that planned a class the file did not have saves it when it ends, and the next one starts from the file. Measured on the reference app in production mode (PHP 8.5, built-in server, opcache with preloading, 900 interleaved requests each way), a request starting from the file took a median 690μs against 800μs, about 14% less. An entry whose class file changed is dropped when read, and `cache:clear` deletes the file

## [2.7.1](https://github.com/gacela-project/gacela/compare/2.7.0...2.7.1) - 2026-10-04

### Added

- `Container::forget($id)` is forwarded from `gacela-project/container` 2.2: it drops what was built for an id and keeps how to build it

### Fixed

- An `afterResolving()` hook that throws for a shared service, such as a handler registry, a plugin stack or a Provider's `set()`, no longer deletes the registration: the built instance is dropped and the next `get()` builds it again. Needs `gacela-project/container` 2.2, now the minimum

## [2.7.0](https://github.com/gacela-project/gacela/compare/2.6.2...2.7.0) - 2026-10-04

### Changed

- Laravel bridge: an `#[Inject]` property that holds null, such as `?Dep $dep = null` or an untyped one, is injected, as Gacela's own container does; only a value construction set is kept. It used to stay null with no error
- Behaviour that changes with the fixes below: with several `addAppConfig()` calls the merge now runs layer by layer, so a later call's base file no longer overrides an earlier call's environment or local file; `debug:graph --compare-to` now refuses `--check`, `--rules` and `--allowed-cycles`; and a DTO shape whose property names differ only in case is refused at bootstrap

### Fixed

- A `#[ServiceMap]` service whose name ends in a pillar suffix, such as `PriceConfig` or `HttpClientFactory`, no longer shares the cache entry of the module's own Config or Factory: `getPriceConfig()` returned the module's Config, or `getConfig()` failed with a TypeError, depending on which was resolved first
- An environment config file is found when the config path has a dot before the file name, such as `./config/*.php` or `config.d/*.php`: the env suffix went before that dot (`-prod./config/*.php`), so `app-prod.php` was read by neither the base nor the environment layer
- A config value holding a closure, or an object without `__set_state()`, no longer breaks every bootstrap after the first with the file cache on: such a configuration is not cached, and a cache file that fails to load is treated as a miss
- With several `addAppConfig()` calls, config precedence holds layer by layer as documented: a later call's base file no longer overrides an earlier call's environment or local file
- `validateConfigSchemaOnBoot()` written in `gacela.php` or `gacela-{env}.php` takes effect when `Gacela::bootstrap()` is also given a closure; it was dropped when the two setups were merged
- `resetInMemoryCache()` written in `gacela.php` or `gacela-{env}.php` takes effect when `Gacela::bootstrap()` is also given a closure; it was read before those files were merged, so a re-bootstrap kept the previous one's resolver caches
- Symfony bridge: a service built by a factory no longer fails container compilation when its class has an `#[Inject]` constructor parameter; the pass wrote that argument into the factory's arguments
- Symfony bridge: `#[Inject]` is honoured on a `parent:` service, which has no class of its own when the pass runs; Symfony's autowiring filled the slot instead. An argument the parent sets counts as a conflict too
- Laravel bridge: `#[Inject]` on a constructor no longer makes the listener call that constructor a second time after Laravel built the object, which ran its side effects twice and failed on a readonly promoted property
- `#[Plugin]`, `#[Tag]` and `#[AsListener]` are found in files that import them grouped (`use Gacela\Framework\{Attribute\Tag}`) or through an aliased namespace, in a braced namespace, with keywords in another case, after a comment line starting with `class`, and in every class of a file with several; each of these was dropped without a problem reported
- An `#[AsListener]` method a class takes from a trait is registered even when the class's own file names no Gacela attribute
- `debug:graph --compare-to` refuses `--check`, `--rules` and `--allowed-cycles` instead of returning before reading them: a CI step passing both exited 0 with a cycle present, or with a rules file that does not exist
- `debug:graph` and the module assertions no longer report a dependency between a module and another nested in its directory when neither imports the other: the parent read the nested module's files, and a nested module's imports of its own code counted as a dependency on its parent, so `--check` failed on a cycle that was not there
- `cache:warm` leaves out modules under a root `Tests\`, `Test\`, `Fixtures\` or `Benchmark\` namespace, as it already did for those segments deeper in a namespace
- `dto:generate` writes a class that compiles when a description holds a closing comment marker or a line break, and a shape whose property names differ only in case (`name`, `Name`) is refused when declared instead of generating two `getName()` methods
- `make:module` and `make:file` name classes after the module's namespace, not its directory: a psr-4 root such as `modules/billing-core/` generated `billing-coreFacade`, which does not parse
- An `afterResolving()` hook that throws for a service registered with `addFactory()` or `addLazy()` no longer deletes the registration, which left every later `get()` returning null
- `debug:module --json` reports an unknown module as `{"error": ...}`, like `debug:dependencies` and `debug:container`, instead of a plain text line
- A class registered with `addHealthCheck()` that is not a health check is refused with `HealthCheckNotResolvableException` before it is built; through the container its constructor ran, then a second build without arguments failed with an `ArgumentCountError`
- A refused package's `#[Plugin]`, `#[Tag]` and `#[AsListener]` classes stay out when a module path is written with a `./` or `..` segment; the scan compared the unnormalized path against the normalized refused directory
- `ScopedCache` keeps a dependency whose child key is numeric (`'42'`) across a restart, so invalidating its parent still clears it
- A numeric top-level config key such as `'404'` keeps its name when sources are merged, so an environment file overrides it instead of appending a renumbered copy, and looking up a missing key in an app that has one raises `ConfigException` instead of a `TypeError`
- PHPStan: `getProvidedDependency()` with a key that may be one of several classes is typed as their union, not the first one; a key that may also be a plain string stays `mixed`
- Static analysis: the `#[Cacheable]` key check reads a key passed by position, `#[Cacheable(60, 'user')]`, not only `key: 'user'`
- `cached()` called without a method name from a helper caches the `#[Cacheable]` method that called the helper, as the static analysis rule already assumed; the helper's own name was used, and since it has no attribute the callback ran on every call
- `make:file` checks every template before writing: a declared kind without a published stub left the files generated before it on disk and threw, and `--dry-run` promised the file. It now writes nothing, names the stub to publish and exits 1
- `migrate:service-map` leaves a file alone when the class or its imports share a line with other code, such as a one-line file; it inserted the import and attribute above `<?php` and reported success

## [2.6.2](https://github.com/gacela-project/gacela/compare/2.6.1...2.6.2) - 2026-10-02

### Changed

- The coding-agent guide (`resources/agents/gacela.md`) keys a provided Facade by its class name, `#[Provides(CustomerFacade::class)]` read with `getProvidedDependency(CustomerFacade::class)`, which is typed, so agents following it no longer add a `@var` above the call

## [2.6.1](https://github.com/gacela-project/gacela/compare/2.6.0...2.6.1) - 2026-10-02

### Fixed

- Laravel bridge: Gacela's request state is also reset when Octane receives a request, not only when it ends one. Octane skips `RequestTerminated` when a request throws out of its gateway, which left that request's state to the next

## [2.6.0](https://github.com/gacela-project/gacela/compare/2.5.0...2.6.0) - 2026-10-02

### Added

- Reading a plugin stack `gacela.php` never declared names the classes carrying `#[Plugin]` for it, which only join a declared stack, and gives the fix: `addPluginStack(Contract::class, [])`. They are read only after the stack is found missing ([#956](https://github.com/gacela-project/gacela/issues/956))
- `GacelaConfig::addConfigCacheWatch(...$paths)` rebuilds the merged config cache when a watched file, or a file a watched glob matches, changes though no config file did, for values your code computes, such as a config class whose output is stored. `enableVerifiedConfigCacheWarm()` makes `cache:warm` write a cache that checks its sources on every hit, for a tool whose users warm while they still edit config. `cache:warm` now says when it wrote no merged config cache ([#958](https://github.com/gacela-project/gacela/issues/958))
- Symfony bundle and Laravel bridge reset Gacela's request state between requests: the bundle through a `kernel.reset` service (FrankenPHP worker mode, RoadRunner, Messenger workers), the bridge after each Octane `RequestTerminated`. Both now require `gacela-project/gacela` `^2.5` ([#941](https://github.com/gacela-project/gacela/issues/941))
- `debug:events` lists the `#[AsListener]` methods covering each project event, marked as such, in text and as `attributeListeners` in `--json`; `--listened` counts an event only they handle. Framework events are never matched, since their dispatch sites do not read them ([#955](https://github.com/gacela-project/gacela/issues/955))

### Fixed

- `gacela.suffixExtends` reports a `*Factory`, `*Config`, `*Provider` or declared kind only in a namespace with a Facade the resolver would start from (`{Module}Facade` or `Facade`, extending `AbstractFacade`). A `LazySeqConfig` beside a `LazySeq` collection was reported as a pillar ([#959](https://github.com/gacela-project/gacela/issues/959))

## [2.5.0](https://github.com/gacela-project/gacela/compare/2.4.0...2.5.0) - 2026-10-02

### Added

- `Gacela::resetRequestState()` clears one request's services in a long-running worker (FrankenPHP, Octane, RoadRunner) and keeps the warm caches. See `docs/long-running-runtimes.md` ([#941](https://github.com/gacela-project/gacela/issues/941))
- `#[Plugin(Contract::class, priority: 10)]` joins a class to a plugin stack declared in `gacela.php`. `cache:warm --attributes` stores the members, and `doctor` checks them ([#881](https://github.com/gacela-project/gacela/issues/881))
- `#[Tag('name')]` adds a class to a tag without naming it in `gacela.php`. `tagged()` yields the ids `gacela.php` tagged, then attribute members by class name, then a module Provider's own. Same scan, cache file and `doctor` check as `#[Plugin]`, read on the first tag read ([#881](https://github.com/gacela-project/gacela/issues/881))
- `#[AsListener]` on a public method listens to an application event without a line in `gacela.php`. The event is the attribute's argument or the first parameter's type. The class is resolved like `Gacela::getRequired()`. It serves events a module dispatches through its provided `EventDispatcherInterface`, after the `gacela.php` listeners; the framework's own dispatch sites never read it, so resolution costs the same. Same scan, cache file and `doctor` check as `#[Plugin]` ([#881](https://github.com/gacela-project/gacela/issues/881))
- A package found through `extra.gacela.config` contributes `#[Plugin]`, `#[Tag]` and `#[AsListener]` members from its own psr-4 directories, read inside its own namespaces only. A refused package contributes none. The discovered-package cache now records those directories, so a list cached by 2.4 is read from `installed.json` again once ([#881](https://github.com/gacela-project/gacela/issues/881))
- `debug:plugins` lists each plugin stack's members and each tag's ids in the order they are read, and the `#[AsListener]` methods, with where each was declared (`gacela.php` or the attribute); ids a module's Provider tags at runtime are not listed. A `#[Plugin]` naming an undeclared stack is listed as never read. `--json` too ([#881](https://github.com/gacela-project/gacela/issues/881))
- `agents:install` points the project's `AGENTS.md` at a coding-agent guide shipped in the package. See `docs/coding-agents.md` ([#942](https://github.com/gacela-project/gacela/issues/942))
- `GacelaTestCase::failureMessageOf()` returns the message of an assertion expected to fail ([#904](https://github.com/gacela-project/gacela/issues/904))

### Fixed

- With the file cache on, an edited config file or `addAppConfig()` declaration now rebuilds the merged config cache. Before, it was ignored until `cache:clear`. A cache written by `cache:warm` is served unchecked, as before. Older cache files are not read, so an upgrade rebuilds once ([#937](https://github.com/gacela-project/gacela/issues/937))
- `gacela.suffixExtends` reports only classes the resolver would pick up (`{Module}{Suffix}` or the bare suffix, every `*Facade`), skips config extenders, and its tip leads with the rename ([#940](https://github.com/gacela-project/gacela/issues/940))
- `make:module --minimal` writes a Factory that passes PHPStan
- `make:module` and `make:file` write under the project root when run from a subdirectory ([#926](https://github.com/gacela-project/gacela/issues/926))
- `migrate:service-map` inserts its import in sorted position ([#912](https://github.com/gacela-project/gacela/issues/912))
- `dto:generate` names the project root it read when no shape is declared ([#903](https://github.com/gacela-project/gacela/issues/903))
- `doctor` reports an `extendService()` id that a module Provider also `set()`s, which left it unextended ([#902](https://github.com/gacela-project/gacela/issues/902))
- `bootstrapModule()` doubles win over `gacela.php` registrations for the module under test
- Symfony bridge: `#[Inject]` on a Symfony service no longer fails the container build under `GacelaBundle` ([#908](https://github.com/gacela-project/gacela/issues/908))

### Changed

- Module discovery reads each class's `extends` chain from source and loads only possible Facades: 1018 to 370 classes loaded on this repository, same 143 modules

## [2.4.0](https://github.com/gacela-project/gacela/compare/2.3.0...2.4.0) - 2026-08-17

### Added

#### Your application's own events

The dispatcher, the guard, the inheritance matching and the tooling were all scoped to the framework's own introspection events. A project can now dispatch its own through the same dispatcher, which is how one module reacts to another without depending on it.

- The dispatcher is an ordinary dependency: `getProvidedDependency(EventDispatcherInterface::class)` in a Factory, resolved to whatever `setEventDispatcher()` installed. Nothing was added to `AbstractFacade`/`AbstractFactory` — that is the point. An application binding for the id still wins, and so does a module Provider registering its own
- Registered on the module scope rather than the application container, so `debug:container` and `validate:config` keep describing the application
- `debug:events` lists a project's events beside the framework's, marked `project`, with a `source` field in `--json` and a count in the summary. Found under the paths discovery already walks — never `vendor/` — by implementing `GacelaEventInterface` or being named `*Event`, narrowed by `setProjectNamespaces()`
- `doctor` judges a listener target against that catalog: a listener registered on a class that forgot `implements GacelaEventInterface` can never fire, which nothing reported before
- `GacelaTestCase::assertEventDispatched()` answers from the recording `bootstrapGacela()` already installs, for a project's events as readily as for Gacela's
- `EventDispatchingCapabilities` is marked `@internal`: it is how the framework's own pre-injection classes dispatch, and an application injects the dispatcher instead
- The reference application shows the module-to-module case: `Billing` announces `InvoiceIssuedEvent`, `Notification` handles it, and a test asserts Billing depends on `Customer` and nothing else. See [your own events](docs/events.md#your-own-events)

#### PSR-14 interop

- `setEventDispatcher()` accepts a `Psr\EventDispatcher\EventDispatcherInterface` — Symfony's, Laravel's, any of them — and wraps it, so a hosted application routes Gacela's events onto the bus it already has. `psr/event-dispatcher` is now a hard requirement; it is interface-only
- PSR-14 cannot be asked what it listens to, so the adapter's `hasListeners()` answers true and every dispatch site allocates. The cost falls only on an application that supplied one: with none, the hot-path guard is the single array lookup it always was (`EventDispatchBench` unmoved). To answer narrowly, implement Gacela's interface directly
- `Psr14EventDispatcher` goes the other way, for a library that expects PSR-14: it returns the event, honours `hasListeners()`, and does not dispatch one that arrives already stopped. `ConfigurableEventDispatcher` deliberately does not claim the interface itself — its `void` return satisfies the signature and breaks the contract

#### A module can declare its public API

A module's surface is wider than its Facade — DTOs, enums, value objects, events — and until now the only way to say so was an ignore list in `phpstan.neon`, repeated in `psalm.xml`, outside the module that owns the class.

- `#[PublicApi]` on a class, interface or enum: the two opt-in cross-module rules stop reporting it. Not inherited, so publishing a base class does not publish everything that extends it
- A namespace convention beside it — `publicApiSegments` (PHPStan) / `<publicApiSegment>` (Psalm), defaulting to `Shared`, `Transfer`, `Dto` and `Event` — so `App\Billing\Shared\Invoice` is exported with no annotation at all. Segment names matched whole at any depth, never as prefixes: `Event` leaves `EventHandler\` alone. An explicit empty list turns the convention off
- Read by plain reflection in the shared analyser rather than through each host's attribute API, so PHPStan and Psalm agree by construction
- `dto:generate` marks what it writes: a declared shape is data crossing a boundary by definition
- `debug:module <name>` prints a `Public API` section, and `--json` a `publicApi` key, so the surface is readable without opening files
- `DeclaredModuleDependencyRule` is deliberately *not* exempted. Publishing a class says it may be touched without the Facade, not that two modules may be coupled — and `debug:graph --check` enforces the same rules file without ever seeing an attribute
- The reference application dropped all four of its `ignoreReceivers` / `<ignoreReceiver>` entries as a result. See [what a module exports](docs/module-boundaries.md#what-a-module-exports)

#### `migrate:service-map`

Writes the `#[ServiceMap]` attribute for every pillar accessor still resolved from a `@method` docblock — the resolution 3.0 removes — across the whole project in one run.

- `--dry-run` writes nothing; an optional argument narrows to paths containing it
- Textual and idempotent: adds only the attribute and, when missing, its import; a second run is a no-op
- An accessor whose `@method` type is not a single class name (`A|B`, `?A`, `array<A>`, `self`) is left alone, and `gacela.serviceMapMissing` no longer suggests `A|B::class` for it

#### `debug:events`

Lists every event the framework can dispatch, which of them your project listens to, and which fire on the class-resolution hot path.

- The catalog is read off the event classes, so a new event appears without anybody remembering it
- A listener that matches by inheritance is shown against every event it covers, naming the registered target
- An optional argument narrows by class name, `--listened` keeps only watched events, `--json` emits the same document; says when `disableEventListeners()` is in effect
- The [event catalog in the docs](docs/events.md) is checked against the classes on disk in both directions

#### Cacheable events

- `CacheableHitEvent` and `CacheableMissEvent` make a `#[Cacheable]` hit rate measurable; the miss carries what the callback cost (`computeNanoseconds()`/`computeMilliseconds()`) and the TTL. Free when nothing listens

#### What a run actually looked at

`doctor` and the module listings now say what discovery walked, in text and as `scanned`, `unscanned`, `filter` and `modules` in `doctor --format=json`:

- **Paths walked** — `Scanned: src`, always on `doctor` and on `list:modules`, `debug:modules`, `debug:graph` when they find nothing
- **Paths skipped** — an `appModulePaths` entry that is not a directory is reported as `Not scanned, not a directory: …`, and by a new `module paths` doctor check so `--strict` can fail on it
- **The filter** — `doctor` names it and how many modules it matched, including none, which used to end in `All checks passed`

#### Module test slices

`GacelaTestCase::bootstrapModule($appRoot, InvoiceFacade::class, doubles: [...])` bootstraps one module with its neighbours replaced — the everyday test of a modular application, which needed a bootstrap plus three override APIs and the question of which one applies to which kind of dependency.

- Narrows module discovery to that module's directory, so `doctor`, `list:modules` and `debug:graph` answer about one module
- Routes each double by what it is: a pillar instance to `swapModule*()`, a class or interface to a binding, a lazy service and a resolved-class override, a container id to a service extension — the only reach a bootstrap has into a module's own Provider
- Refuses a double that is not an instance of the class it is registered under; a Facade left `final` cannot be doubled by anyone, so replace that module's Factory instead

#### Module boundaries in PHPUnit

`Gacela\Console\Testing\ModuleAssertions` is a standalone trait with `assertModuleDependsOnlyOn()`, `assertNoModuleCycles()` and `assertModuleRulesHold()`.

- Reads the graph, allowed-cycles file and `module-rules.json` that `debug:graph --check` reads, so a boundary holds in the test and in CI or in neither
- Every failure names the offending edge and the `use` statement behind it, as `file:line`
- In the `Gacela\Console` namespace because the graph is built by scanning source files, and `Gacela\Framework` must not depend on `Gacela\Console`

#### Reference application

An invoicing SaaS under `tests/Feature/ReferenceApp/`, wired with every feature at once and run on every pull request. Five modules, a three-layer harness — behaviour, every shipped command, and a guard that fails when a new `GacelaConfig` method, attribute or command is not used by it — and both analysers over the application with the opt-in architecture rules turned on. See [docs/reference-app.md](docs/reference-app.md).

#### Package discovery

A Composer package can contribute to a Gacela application by being installed. It declares its own config file in `composer.json` — `extra.gacela.config`, returning the same `callable(GacelaConfig)` a project's `gacela.php` returns — and everything it declares is merged before the project's own, so the project always has the last word. Until now a package's listeners, plugin members, `#[Provides]` providers, suffix types, DTO schemas and doctor checks had to be pasted into every consuming project by hand and kept in sync by hand. See [shipping a Gacela package](docs/packages.md).

- `vendor/composer/installed.json` is read once and the resolved list is cached; only packages declaring the key are considered, and `vendor/` is never scanned for config files
- `dontDiscover(['vendor/pkg'])` opts a package out and `dontDiscover(['*'])` turns discovery off; opt-outs accumulate across the bootstrap closure and `gacela.php`
- A `PackageConfigMergedEvent` per package makes the merge order observable, `debug:container` attributes what each package put in the container, and a `discovered packages` doctor check reports a declared config file that is missing or does not return a callable
- A broken declaration never stops the boot — it is reported, not thrown

### Fixed

- **A service registered with `addLazy()`, `addFactory()`, `addAlias()` or a definition now answers a constructor parameter naming it.** Nested resolution consulted the bindings alone, so the container autowired a *second* copy of the class instead — and where the class could not be autowired, the first resolution of an unrelated consumer died naming a scalar parameter of a class nobody asked it to build. Fixed in `gacela-project/container` 2.1.0, which this release requires ([#885](https://github.com/gacela-project/gacela/issues/885), [container#195](https://github.com/gacela-project/container/pull/195))

- **The four pillars are built from the whole of `gacela.php`, not from `addBinding()` alone.** The container the class resolver constructs a Facade, Factory, Config or Provider from was seeded with bindings and contextual bindings and nothing else, so `loadDefinitions()`, `addAlias()`, `addFactory()`, `addProtected()`, `addLazy()`, tags, handler registries, plugin stacks, `extendService()` and `afterResolving()` reached every container except the one a project meets first: an interface declared in a definitions file resolved happily from `Gacela::container()` and threw `DependencyNotFoundException` the moment a Factory asked for it in its constructor. Both containers are now configured through one code path, in one order. The pillar container applies the configuration silently — `BindingRegisteredEvent` describes the configuration, which is walked once however many containers apply it, so listener counts and `assertBindingRegistered()` are unchanged
- **`debug:modules --check` asks the container that builds the pillars.** It read the bindings of `Gacela::container()`, which is not the one doing the building — so where the two disagree it reported a pillar as buildable that the class resolver cannot build, which is the one failure the flag exists to find
- **A second bootstrap in one process resolves against its own bindings.** `AbstractClassResolver` memoized the merged `gacela.php` on the instance, and those instances are held by a trait static that no reset reaches — so an application that had used a `#[ServiceMap]` accessor went on resolving its pillars from the previous application's configuration, reported as "no concrete class was found" for a binding that was plainly there
- **`setAppModulePaths()` written in `gacela.php` is honoured.** The setup merger carried 24 properties and not that one, so the value survived only from a bootstrap closure: every command walked the whole application root, and `doctor`'s own `module paths` check reported the list that was not in force
- **`doctor` no longer reports a `#[Provides]` method that declares a `Container` parameter.** That is the shape the attribute documents, and the scanner reads the signature and passes the container through — a project writing it could not have a green `doctor --strict`
- **A `#[Provides]` method that resolves the id it declares throws `CircularProvidesException`** naming the provider, the method and the id — instead of a stack overflow with a hundred thousand anonymous-closure frames. A loop through a second id names the whole chain
- **Event listeners registered in a bootstrap closure and in `gacela.php` at the same time now all fire.** The merge replaced one side's generic listeners and the bootstrap memoized the pre-merge dispatcher, so one set was silently dead
- **`doctor` and `debug:events` report the listeners registered in `gacela.php`.** The merge put them on the dispatcher without recording them on the setup both commands read, so the two commands whose job is to answer "what is listening" answered `no specific listeners registered` about a listener that was firing. The merged setup is now the record and the dispatcher is derived from it
- **A dispatcher passed to `setEventDispatcher()` is no longer discarded when a listener is registered too.** The merge built a `ConfigurableEventDispatcher` to hold the listeners and installed it over the top; that class is `final`, so an application's own dispatcher could never be the one kept, and a `gacela.php` with any listener in it silently dropped the application's bus after the first couple of events. A supplied dispatcher and the configured listeners are now composed — the listeners run, then the event reaches the supplied dispatcher if its `hasListeners()` wants it. **Changes what an existing `setEventDispatcher()` user observes** — see [UPGRADE.md](UPGRADE.md#23--24)
- **`debug:events` says when a custom dispatcher is installed**, in the text output and as `summary.customDispatcher` in `--json`: the listener table is what the configuration registered, and a supplied dispatcher carries every event on to a bus the command cannot see into
- **A `#[Cacheable]` custom key is scoped to the class and method that produced it.** Two classes with the same template shared one entry, and custom-keyed entries were invisible to `clearMethodCacheFor()`. **Stored keys change shape** — see [UPGRADE.md](UPGRADE.md#23--24)
- **`addAppConfig('config/*.php')` no longer reads the environment files into the base layer.** The pattern `bin/gacela init` scaffolds is globbed literally, so it matched `config/app-prod.php` and `config/app-prod-eu.php` too — and matched them as part of the *base* layer, before the `APP_ENV`-and-dimensions chain that selects one was applied. A key the base file also set came out right only by accident of `glob()` ordering; a key set **only** in an environment file had nothing to overwrite it, so a developer silently read the production value. A match named after another match plus one or more trailing `-<segment>` parts is now that file's environment layer and is excluded from the base. Anchored on another matched file, so the exclusion can never empty a base layer. **Changes what a wildcard config path loads** — see [UPGRADE.md](UPGRADE.md#23--24)
- **`doctor` names every file excluded from a base config path.** The rule above reads filenames, and a filename carries no intent: a `config/app-extra.php` written for some other purpose is excluded too. The new `config environment layers` check reports each one with the base file it is taken to refine and the values that put it in play (`read only when APP_ENV=prod and APP_REGION=eu`), so the trade is a reported non-load and never a second silent one. A pass, not a warning — for any project using `APP_ENV` or a dimension this is what correct looks like
- **`@method` service resolution reads every form of `use` statement.** A group import, a comma list, or a group wrapped across lines fell back to the caller's namespace — a `MissingClassDefinitionException`, or a silent wrong injection
- **A stale class-name cache entry heals itself.** Rename a Factory, Config or Provider and deploy without clearing the cache dir, and resolution died on a `TypeError`; the persisted hit is now validated and re-found when stale, at no warm-path cost
- The "no modules found" hint said discovery goes by filename suffix; it goes by inheritance from `AbstractFacade`, and the hint now says so
- The suffix-mismatch doctor check named `SuffixTypesBuilder::addFacade`, which `gacela.php` cannot call; it names `GacelaConfig::addSuffixTypeFacade()`, and a test fails when any remediation names a method that does not exist
- **`doctor`'s unresolved-pillar check no longer blames autoloading for every failure.** `AppModuleCreator` discarded whatever resolution threw, so a `DependencyNotFoundException` out of the pillar's own constructor was reported as "the file is there and nothing can load it — check the `namespace` declaration", with the namespace, the psr-4 prefix and the class all fine. The thrown class and message are now on the detail line, and the namespace advice is offered only when the class genuinely does not exist
- **`gacela.facadeOnlyDelegates` no longer recommends methods `AbstractFacade` does not have.** It read "must only delegate to `$this->getFactory()/getConfig()/getProvider()/getResolvedType()`", and three of those four end in `Call to undefined method` on a plain Facade. The tip now names the one root the base class declares and the trait behind each of the others, and the same test that guards the doctor remediations now walks the analyser messages too

### Changed

- **`CrossModuleMethodCallRule` no longer reports a call on a `Throwable`.** Catching a neighbour's exception and reading `getMessage()` is not a boundary crossing; reported, it made every typed `catch` a finding — 24 of 53 on a 1100-file codebase. `new ShopException(...)` is still the sibling rule's business
- **The same rule takes an `ignoreReceivers` list** for value objects a project treats as public contracts, matched by `is_a()` so an interface covers its implementations. `ignoreReceivers` in the neon service arguments, `<ignoreReceiver>` under `<crossModule>` for Psalm
- **`registerSpecificListener()` matches by inheritance.** `AbstractGacelaClassResolverEvent::class` covers all four resolver events and `GacelaEventInterface::class` covers every event. Previously a parent class or interface matched nothing — see [UPGRADE.md](UPGRADE.md#23--24). Applicable listeners are memoized per event class; `EventDispatchBench` is unchanged
- The listener callable is typed through the event class (`@template T of GacelaEventInterface`), so a listener declared against the wrong event is a static-analysis error. The `docs/events.md` recipe for logging resolved classes is one specific listener on the abstract parent
- The `event listeners` doctor check no longer warns about an interface or abstract target, since those now fire
- Every CI job declares `timeout-minutes` (10/20/45), so a stalled runner is a red check to re-run instead of a six-hour block. A test fails the build if a new job forgets one

### Internal

- Every `informational` benchmark carries `#[RetryThreshold(20)]`. `phpbench.json` sets a suite-wide threshold of 5 and a phpbench retry is **unbounded** — `setRetryLimit()` exists and nothing calls it — so a group whose numbers are reported and never asserted was paying open-ended CI time to stabilise a reading nothing reads. Measured on `ScopedCacheBench`, one machine, one commit: 34s at threshold 5 against 6.3s at 10. That is what made the performance guard's baseline step run 11–12 minutes and get killed by the job timeout while the gate step beside it passed in 15 seconds — a red check that was never a regression. The `gate` group keeps the strict 5, and a test fails if either side drifts

## [2.3.0](https://github.com/gacela-project/gacela/compare/2.2.0...2.3.0) - 2026-08-15

### Added

#### Doctor checks

- **plugin stacks** and **handler registries** report a registration that cannot be satisfied: a missing class, or one that does not implement its contract. Both resolve on first access, so nothing else checks them; registry findings name the key
- **unresolved pillar files** and **undiscovered facades** report a module that is not where it looks: a pillar file on disk that resolves to nothing, and a facade PHP cannot load or that does not extend `AbstractFacade`
- **unusable `#[Provides]`** reports a method that cannot supply what it promises: non-public (the scanner reads public methods only), a required parameter (`ArgumentCountError`), or a `void`/`never` return (the id answers `null`). An optional parameter is not a fault
- **duplicate provided id** reports one id declared twice on the same Provider: the last method wins, every one before it is dead, and all of them read as live
- **cacheable storage** reports `#[Cacheable]` on the default backend, which dies with the process, so under PHP-FPM an hour's TTL is recomputed every request
- More inert declarations: an `extendService()` id no Provider `set()`s, a listener target no dispatched event can be, an `addAppConfig()` path matching no file, a tagged id nothing can answer, listeners registered under `disableEventListeners()`, an unwritable cache directory, a namespace a package's `composer.json` never mentions, and stale editor metadata
- Print only the checks that found something with `doctor --only-problems`. Twenty-four checks is a lot of "✓" to read to find the one "⚠", and `--strict -q` fails a build without saying what failed

#### Static analysis

- `gacela.cacheableWithoutCachedCall` / `GacelaCacheableWithoutCachedCall`: a `#[Cacheable]` method that never reaches `$this->cached()` is simply not cached, the attribute being metadata `cached()` reads. On by default, and judges the class, since `cached()` may live in a documented private helper
- `gacela.cacheableKeyIgnoresArguments` / `GacelaCacheableKeyIgnoresArguments`: a key with no `{N}` placeholder is the same string for every call, so `getUser(2)` is answered with user 1's row. On by default
- `gacela.serviceMapMissing` / `GacelaServiceMapMissing` finds the pillar accessors 3.0 removes, naming the `#[ServiceMap]` to paste. Off by default, since a `@method` accessor is not wrong on 2.x

#### JSON output

- `debug:dependencies`, `debug:container` and `debug:modules` share one vocabulary: `parameters` and `tree` mean the same in all three, `processMemoryBytes` is a number rather than `10 MB`, an empty binding map stays `{}`, `total` counts distinct classes while `tree` repeats one two parents ask for, and `summary` counts `faults` apart from `unresolvable`
- `doctor` carries each check's `name`, `status`, `details` and `remediation` under an overall `status`, narrowed by `--only-problems`; `debug:config` marks every key `declared`, `undeclared` or `missing`; `list:modules` writes `null` for a pillar a module does not have; `validate:config` also gained `--strict`, failing on warnings as `doctor` does
- Every refusal answers with a document too, and `--json` alone is never a gate — only `--check` turns a verdict into an exit code

#### Commands

- `debug:modules --check` fails on an unsatisfiable pillar. Only faults fail it: a union or intersection type is a gap in the inspector, not the project
- `debug:provides` finds which Provider declares an id, keeping both rows when two modules declare one; `debug:module` lists a module's own under `Provides (#[Provides])`. Attribute-declared ids only — finding the imperative `set()`s means running the Provider
- `profile:report` names what it never saw finish: a `stop()` misspelling its operation vanished and looked like code nobody instrumented. `--format=json` carries the same answer in an `unfinished` field
- `--dry-run` previews what `make:module`, `make:file` and `stubs:publish` would write, saying "would replace" apart from "would create"
- `ide:meta` generates editor metadata for `getProvidedDependency()`; an id two Providers type differently is listed rather than written

#### Declarations

- `declareDtoSchema()` declares a data shape and `dto:generate` writes the immutable class: typed getters, `with*()` copies, `toArray()` and `fromArray()`. Declarations of one shape union, so a project extends a packaged shape without forking it, and `--check` writes nothing, names each stale file and exits non-zero
- `addPluginStack()` declares an extension point: every implementation of one interface, in declaration order, resolved lazily and read back typed through `getPluginStack()`
- `addResolvableType()` declares a class kind of your own, resolved by suffix like the four pillars and reached through `DeclaredTypeResolverAwareTrait`. The `addSuffixType*()` verbs are now sugar over it, and `make:file App/Wallet Exporter` generates one
- `addConfigDimension()` selects configuration by more than `APP_ENV`, so `config/app-prod-eu.php` refines `config/app-prod.php`. The merged-config cache is keyed by the whole tuple
- `extendProviderService()` wraps a service as one Provider registers it, leaving every other module on the same id alone
- `GacelaConfig::setEventDispatcher()` sets a custom dispatcher, which takes precedence over `disableEventListeners()`

### Changed

- Refuse three things that used to be accepted silently. **This changes existing behaviour in all three.** An output format the command does not have, in `doctor`, `validate:config`, `debug:config` and `profile:report`, plus an unknown `profile:report --sort`: `--format=jsno` printed the text report and exited `0`. A `make:file` kind Gacela does not have, instead of generating the closest pillar — `Repository` wrote a `Factory` — refused with the `addResolvableType()` call that would make it real. And an overwrite in `make:module` or `make:file` without `--force`, every target checked before the first is written
- Accept `--json` on every command that can emit it; `--format` still chooses among the commands offering a real choice
- Point a "cannot resolve" error at the file already in the module directory — one whose namespace does not match, or one extending the right base under a name no finder rule builds — and name it in the "module has no `Factory`" error too. Read from the file's tokens, not name similarity, which would offer `WalletFacade` as the missing Provider
- Skip loading a file where no class extends anything, and ask whether a class is a Facade before building a module out of it: 454 of 1627 classes here never load, and 1292 constructions become the 121 kept. About 13 ms off a median discovery run each
- Memoize the resolvable-type normalization in `DocBlockResolver`: service resolution 10–16% faster on all four `DocBlockResolverBench` subjects, cleared by `Gacela::resetCache()`
- Resolve a class name to its kind through the configured suffixes rather than the four literal pillar names, so `overrideExistingResolvedClass()` takes effect under `addSuffixTypeFacade('PublicApi')`
- Say what an empty module listing means, in `list:modules`, `debug:graph` and `debug:modules` alike: a Facade whose namespace composer cannot map
- Name the class in the docblock-fallback deprecation as `\Fully\Qualified\Name::class`, so the `#[ServiceMap]` line it suggests pastes into any namespace unchanged

### Fixed

#### Resolution

- Stop `#[Inject]` hiding a parameter the container cannot satisfy. It short-circuited the inspection, so `debug:modules --check` exited `0` for a module that throws `DependencyNotFoundException` when built; it now labels the answer rather than being it, and a named class that does not exist is a fault
- Stop matching a pillar by resemblance: a class is one because it **is** one, not because its name contains the word (a `ConfigReader` service was returned as the module's `Config`, ignoring an explicit `#[ServiceMap]`); a short name resolves against the name an import defines, not the end of the `use` line, so a facade called exactly `Facade` no longer matches any neighbouring `*Facade` import; and an accessor is found by its `@method` tag, not the first docblock line naming it
- Read `gacela.php` once when bootstrapping without a closure. Everything declared arrived twice: one `addAppConfig()` globbed twice, a plugin declared once ran twice
- Refuse a redefined DTO property when one source declares the same class twice, not only when two sources meet. An identical redeclaration stays allowed

#### Caches

- Keep cache files inside the directory meant for them. `''`, `'/'` and whitespace all normalized to nothing, so `FileCache` wrote `'/<sha1>.php'` and `ScopedCache` persisted its graph to `/`; `APP_ENV` is now held to a declared dimension's alphabet, since `APP_ENV=../escaped` wrote the merged-config cache outside its directory and `APP_ENV=x/../../pwned` failed silently and booted uncached
- Let the cache directory agree with itself: normalized on every `getCacheDir()` call rather than the first, and the class-name cache keyed by the bootstrap's `projectNamespaces` and suffix types, so two bootstraps sharing a directory cannot serve each other's classes
- Warm the accessors `cache:warm --attributes` documents, without a deprecation per facade. It resolved real methods, which `__call()` never reaches, so every entry it wrote was one nothing could look up
- Preload the framework and its packages by discovery rather than a hand-written list, which linked none of the pillars, the resolvers or either container

#### Commands

- Generate a `gacela.php` naming the project's own namespaces, read from `composer.json`, and create `config/app.php` beside it. `init` wrote the literal `setProjectNamespaces(['App'])`, costing a failed lookup on every cold resolution and resolving the wrong class for a project that has an `App\` module
- Write an array default as one readable expression in `dto:generate`, `debug:dependencies` and `debug:modules`; `var_export()` put `array (` on its own line, mangling generated code and a JSON `detail` field
- Refuse `debug:graph --rules` and `--allowed-cycles` without `--check`: the run was a gate that looked green while checking nothing
- Refuse `make:module --with-tests` on a template that scaffolds no test, and any `make:*` path whose segments cannot be PHP names, before writing anything. Accented and non-latin names are still accepted
- List the `autoload-dev` prefixes too when `make:*` cannot match a namespace: the lookup searches both, and `Known PSR-4:` was built from `autoload` alone
- Stop `validate:config` ticking a binding it just warned about, and `debug:container` calling a container empty while reporting what is in it
- Say whose bindings `debug:module` lists — `Application bindings (project-wide)` — since it reports the same list whichever module is named
- Emit a document from `profile:report --format=json` on the two runs that report nothing, and round the per-operation `total_duration` in `Profiler::getStats()` like every other duration there
- Report an `extendProviderService()` id the named Provider never `set()`s, as `doctor`'s own docblock promised
- Report a `#[Cacheable]` key whose placeholders all point past the arguments; one in range is enough, and a variadic is not judged on the index

#### Error messages

- Name the module and the file when an undeclared `Factory` or `Config` is called, instead of `Call to undefined method …@anonymous::createThing()`
- Point the resolver's advice at something that exists: the kind that failed, the module-prefixed class in its `E.g.` line, the class-not-found tips on both exceptions naming a class, and the namespace `ServiceMap` actually lives in
- Name what was meant when configuration goes wrong: the file in "must return a `callable(GacelaConfig)`" and in "The PHP config file must return an array…", which always said `gacela.php` and so sent you away from a broken `gacela-prod.php`, and the available keys from all six typed getters
- Report an `--allowed-cycles` file's shape before judging its entries, saying either to wrap a stray entry in `[ ]` or that `--rules` is the flag taking an object
- Say a plugin's class does not exist, instead of reporting it as one that "does not implement" the contract
- Throw `GacelaNotBootstrappedException` from `Config::getInstance()`, as `Gacela::container()` already did, so catching the typed exception no longer misses the commonest case
- Name the cause when `assertServiceResolved()` has no events to read: only `bootstrapGacela()` registers the collecting listener

#### Static analysis

- Stop the rules reporting the impossible: a Facade may delegate to a kind declared with `addResolvableType()`, which `FacadeOnlyDelegates` did not know about; `gacela.suffixExtends` no longer flags a class that already extends something else; and a Facade's static methods are no longer judged on delegation or interface sync, having no `$this`
- Reattach nine orphaned docblocks in the shipped code, left describing nothing when a method was added between a docblock and its signature. A test now fails on any docblock whose next meaningful token is another docblock

#### Bridges

- Ship both bridges complete: `dto:generate`, `ide:meta` and `stubs:publish` are registered in each, `psr/container` is declared in both manifests and `symfony/console` in Laravel's, and test-only requirements are demoted to `require-dev`. A test in each bridge now reads the command directory and fails when the list falls behind
- Answer a mistyped Laravel bridge config key with the one that was meant, as Symfony's config tree does

### Internal

- Clear PHPStan's result cache before the fixture tests analyse. It is keyed on the analysed files, not the rules judging them, so a rule that had stopped reporting still looked green. The clear is checked, the first attempt having passed an unsupported option and been swallowed
- Drive every default-on PHPStan rule from a test. Three of five had unit tests for the analyser and nothing reaching the rule itself, and a rule whose adaptation is broken analyses clean
- Give the method-level static-analysis rules the `MethodAnalyserInterface` the class-level ones have, so both hosts adapt them as a list instead of once per rule
- Move the bridge bootstrapping into `Gacela\Framework\Bootstrap\IntegrationBootstrapper`. Both bridges held a byte-identical copy, including a `resetInMemoryCache()` call each had to learn separately; the host arrives through a closure, so this adds no dependency
- List the commands once in `CommandCatalog` rather than once per registry. The same nineteen were written out in `ConsoleProvider` and in each bridge, and three had already been missed
- Delete `ContextualBindingRegistrar`, a pass-through since container 2.0 shipped `give(null)` (container#169)

### Documentation

- Correct the remedy for a misspelled provided-dependency id: `debug:module` lists what `#[Provides]` declares, not what a Provider registers imperatively, so the module the advice was written for prints `(none)`
- Document `setAppModulePaths()`, which decides how much of a project every CLI command walks: 14,290 filesystem entries against 1,826 when narrowed, same modules found
- Document the Symfony bridge's `enabled` key, asserted by a test against the README

## [2.2.0](https://github.com/gacela-project/gacela/compare/2.1.0...2.2.0) - 2026-08-11

### Added

- Declare which modules may depend on which, in one JSON file read by `debug:graph --check --rules` and by both analysers. `--format=json` writes the findings for a CI job that wants more than an exit code, and a rule that governs no module is reported, so it cannot outlive what it was written about
- Declare what the configuration must contain with `declareConfigSchema()`, read by `validate:config`, `doctor` and `debug:config`. A declared default fills a key no config source provides, without ever overriding one that does; `debug:config` marks every key `declared`, `undeclared` or `missing`; and `validateConfigSchemaOnBoot()` checks the schema on every bootstrap, for local development
- Replace another module in a test with `swapModuleFactory()`, `swapModuleConfig()` and `swapModuleProvider()`, dropped again in `tearDown()`
- Register `GacelaBundle` in a Symfony application, straight out of the framework package: it bootstraps Gacela from the kernel, maps listed Symfony services into it, adds the console commands under a `gacela:` prefix, and warms Gacela's caches from `cache:warmup`
- Register `GacelaServiceProvider` in a Laravel application: the same four things against the application's boot, listed Laravel bindings, the artisan commands and `artisan optimize`. It also honors `#[Inject]` on Laravel-resolved services: on constructor parameters through Laravel's contextual attributes, on properties and setters through `afterResolving`
- Publish the scaffolder's templates into the project with `stubs:publish`; generation reads them per file and falls back to the built-in ones. `doctor` reports a published stub that lost a placeholder, or one the scaffolder never reads
- Register `phpstan-gacela.neon` through `phpstan/extension-installer`, so requiring Gacela is the whole PHPStan setup. Opt out per package with `extra."phpstan/extension-installer".ignore`

### Changed

- Resolve a `#[ServiceMap]` accessor once per class and method under PHPStan. It asks `hasMethod()` before `getMethod()`, so the attribute was read at least twice for every typed accessor

### Fixed

- Ship the Symfony and Laravel bridges to the people installing Gacela. `.gitattributes` stripped both directories from the dist archive, and their namespaces sat in `autoload-dev`, so nothing under `Gacela\SymfonyBridge` or `Gacela\LaravelBridge` reached a consumer. `GacelaInjectCompilerPass` has been unreachable that way since it shipped in 1.14.0
- Serve the rebooted kernel's services after a second `GacelaBundle` boot, instead of the previous kernel's out of a stale locator
- Type a `#[ServiceMap]` accessor whose mapped class PHPStan knows but the analysing process cannot autoload. The extension asked `class_exists()`, so the mapping was dropped and the accessor silently went back to being untyped

## [2.1.0](https://github.com/gacela-project/gacela/compare/2.0.0...2.1.0) - 2026-08-09

### Added

- Run the Gacela architecture rules under Psalm too, each as its own suppressible issue type
- Type `getProvidedDependency(Foo::class)` under Psalm, matching the PHPStan extension
- Report cross-module calls on injected dependencies, which name no class at the call site
- Show the correction next to every rule finding, not only the complaint

### Changed

- Resolve graph imports through a name index instead of comparing every import to every module
- Prune `vendor`, `node_modules` and hidden directories before descending in module discovery
- Exit non-zero from `cache:warm` when a warmup fails, so a broken deploy is not reported green

### Removed

- Drop the abandoned `gacela-project/phpstan-extension` suggestion; its rule is now built in

### Fixed

- Never tell an interface, trait or enum to extend a pillar, which PHP does not allow
- Resolve imported class names the way each host does; under Psalm a `use`d class matched no module
- Strip only the matched psr-4 prefix in `make:module`/`make:file`, and accept list targets
- Let `bin/gacela` run from any subdirectory, bootstrapping with the project root
- Discover facades that extend `AbstractFacade` indirectly, not only direct children
- Parse graph imports with the tokenizer: grouped, multiline, aliased and `use function`/`use const`
- Check the merged configuration cache against its sources in `doctor`
- Validate config without constructing services, so `validate:config` has no side effects
- Treat `ttl: 0` as no expiry in `InMemoryCacheStorage`, matching `FileCache`
- Inherit app-wide resolution hooks in module scopes, for `get()`, `getOrFail()` and `make()`
- Record nested and recursive profiler spans, and drop in-flight ones on `disable()`
- Preserve duplicate module health checks and aggregate them to the worst reported level
- Restore config values, app root and cache dir in `ContainerFixture::restoreContainerState()`

## [2.0.0](https://github.com/gacela-project/gacela/compare/1.21.0...2.0.0) - 2026-08-07

The "one container" release. Module containers are scopes of one app container, so `gacela.php` is walked once per bootstrap instead of once per Factory class: 79 containers against 300 app-wide entries go 18.0ms → 0.07ms.

Two runtime changes: PHP `>=8.3`, and `gacela-project/container` `^2.0.2` up from a `0.x`. Most of what follows comes from the second: `#[Lazy]`, `#[Inject]` on properties, PSR-11-correct `has()`, and container exceptions where 0.x emitted raw PHP errors.

Migration is three mechanical renames. See [UPGRADE.md](UPGRADE.md). Run `vendor/bin/gacela doctor` on 1.21 first, because one of the three fails silently.

### Added

- `GacelaConfig::loadDefinitions()` registers a definition set from an array or a `.php`/`.json` file, app-wide like `addBinding()`. `Container::load()`/`loadFile()` are forwarded, so a Provider can scope definitions to one module. Sources apply after the imperative registrations, so a file overrides `addBinding()`; tags accumulate instead. Paths are used as given, so write them with `__DIR__`. No YAML: pass `Yaml::parseFile(...)`
- `GacelaConfig::afterResolving()` runs a callback on a resolved instance. The id may name an **interface**, so one registration covers every implementation. It fires on `get()`, `getOrFail()` and `make()` in registration order, **once per resolution, not once per instance**, so write callbacks that are safe to repeat. It does not fire for a nested constructor dependency, and one that throws evicts the instance
- `GacelaConfig::tag()` groups services under a label, reaching every module's container; a module adding to a tag in its own Provider stays local to it. Use `tag()` for an unkeyed set you iterate, `addHandlerRegistry()` for a keyed lookup that throws on a miss
- The dependency tree is an actual tree. It comes from the container, so bindings and contextual bindings are already applied, and a missing dependency says *whose* it is. A cycle is marked `(cycle)` and cut, and counts are of distinct classes. `debug:dependencies --tree`, `debug:module` and `debug:container` all draw it; the latter two printed a flat list under a heading that said "tree"
- A Psalm plugin (`Gacela\Psalm\Plugin`) types the pillar accessors from `#[ServiceMap]`, the counterpart of the PHPStan extension. Before, `psalm-gacela.xml` only *suppressed* the error, so the accessor evaluated to `mixed`
- One constructor-plan cache for every container. Gacela's containers are sibling roots configured from the same `gacela.php`, so each used to reflect the same classes again: ten containers resolving one four-level chain drop **~36%**, measured on CI at 90.3μs → 58.0μs. Only reflection output is shared; bindings, aliases, tags, singletons and stored instances stay private to each container. Pass your own `PlanCache` as the container's fourth argument to opt one out
- `Gacela\Framework\Attribute\Inject`, so application code no longer imports a vendor namespace for its one attribute-first surface. It subclasses the container's attribute, which works because attributes are read with `ReflectionAttribute::IS_INSTANCEOF`. Not a `class_alias()`, as first planned: an exact-FQN read follows neither an alias nor a subclass, and the failure is **silent**
- `#[Inject]` targets properties and setters, not only constructor parameters, so it covers classes whose constructor is not yours to change
- `#[Lazy]` joins `#[Inject]`, `#[Singleton]` and `#[Factory]` as an attribute honoured by `AbstractFactory::make()`
- `cache:clear` also clears the container's in-process memos: reflection output held in statics that outlive every container, which no file holds
- `Container::provides()`, `taggedByKey()`, `taggedKeys()`, `lazy()`, `writeCompiledCache()` (now with a build-stamp argument), `writeCompiledFactories()`, `useCompiledFactories()` and `compileReport()` are forwarded. Nothing here calls the compilation methods: writing plans to disk measured a **net loss**, 1.008ms to load a 300-class plans file against 0.233ms saved. They are reachable for an application that has measured its own case

### Changed

- **Module containers are scopes of one app container.** `AbstractFactory` built one per Factory class through `Container::withConfig()`, and that walks the whole of `gacela.php` (every binding, factory, alias, contextual binding, tag and hook) once for each. 79 walks in this repository alone, and the cost grows with an application's wiring, not with its number of modules. Each module now gets a scope of one shared app container, carrying only its own Provider. Isolation is unchanged: registration is not copied and a miss falls through, so a module still cannot see a sibling's provider keys. `extendService()` is app-wide configuration that often decorates a service a module's Provider registers, so each scope schedules those itself, skipping ids the parent owns. 79 containers against 25 app-wide entries go 1.55ms → 0.06ms; against 300 entries, 18.0ms → 0.07ms. An application with little configuration sees none of that, and pays ~2.5% on warm class resolution for the fall-through
- **`gacela-project/container` `^2.0.2`** (was `^0.10.0`). `Container` is `final`, so Gacela decorates it by composition, and the whole surface is now on `ContainerInterface`, where an unforwarded method is a compile error instead of something silently unreachable. `withSelfReference()` removes the closure-wrapping layer, roughly 50 lines across 29 touchpoints, and the `WeakMap` leak with it. `createScope()` is forwarded, so a scope is a decorator like its parent and keeps the Locator and the lifecycle events. `load()`/`loadFile()` return the ids they registered and take an optional per-id callback, so definitions emit `BindingRegisteredEvent` like every other registration. Two upstream fixes land in Gacela's own path: a class-string sharing a name with a function was *invoked* instead of instantiated, and `has()` remembered a negative, so a class declared after the first probe stayed invisible. One caveat, reported rather than absorbed quietly: container 2.0.0 resolved 11-28% slower **cold** than 1.5.0 ([container#181](https://github.com/gacela-project/container/issues/181)), because the per-class argument builder was composed on a class's first resolution. Container 2.0.1 defers that to the second construction, and the four benchmarks that show it now measure +2.1 to +3.5% over 20 paired samples. Gacela's own benchmarks never moved
- **`ContainerStats::memoryUsageFormatted()` is `processMemoryFormatted()`**, and `debug:container` labels it **Process Memory**, which is what it always measured
- **`ConsoleFacade::getContainerStats()` and `ConsoleFactory::getContainerStats()` return `ContainerStats`** instead of an array
- **PHP floor raised to `>=8.3`** (was `>=8.1`). 8.1 is end of life, and 8.2's security window closes in December 2026
- **`symfony/*` widened to `^7.0 || ^8.0`** (was `^6.4`), so Gacela no longer decides a consumer's Symfony major
- **The PHPStan suppression for undeclared pillar accessors is gone.** An accessor you have not declared is reported, not silently typed `mixed`
- Class constants on `AbstractSetupGacela` and `ConfigInterface` declare types, so a subclass redeclaring one is checked at compile time

### Fixed

- **`symfony-bridge` was outside every static analysis tool and the coverage gate.** phpstan, psalm, php-cs-fixer, rector and phpunit's `<source>` all scoped to `src/` and `tests/`, so only its 7 tests ran and nothing ever looked at the file. That is how the `#[Inject]` subclass bug reached `main`, with `GacelaInjectCompilerPass` reading the attribute by exact FQN and silently dropping every `Gacela\Framework\Attribute\Inject`, and how the disjoint `gacela-project/container: ^1.4.0` constraint survived. The bridge is under all five tools plus coverage and the mutation gate now, at 100% MSI
- **`doctor`'s filename check could not see the mismatch it exists to catch.** `FilenameMismatchCheck` drove off resolved pillar classes, and a class whose file basename does not match its short name does not autoload under PSR-4, so the pillar came back `null` and `doctor` reported "every pillar class matches its filename" and exited 0 on exactly the module whose provider silently never runs. It only had teeth under classmap autoloading. It now also reads the module directory, located from the facade, and compares each file's declared class against its basename with a token scan. Both rename directions are covered
- **`Gacela::resetCache()` flushed a `#[Cacheable]` backend the application registered.** It reached `CacheableTrait::clearMethodCache()` through `AbstractFacade::resetCache()`, and that calls `clear()` on whatever storage is configured. So on any application that followed `docs/caching.md` and wired APCu or Redis, resetting Gacela's caches emptied the whole store. It bit hardest in test suites, where `GacelaTestCase::bootstrapGacela()` resets once per test. It now clears only the framework's own in-memory default; calling `clearMethodCache()` yourself still clears everything, as its docs say
- **A second `Gacela::bootstrap()` served the first one's config.** `ConfigFactory` memoized the merged config in a `private static` and returned it before looking at the setup it was constructed with, so re-bootstrapping in one process kept the first bootstrap's merged config, bindings included. That is the scenario `UPGRADE.md` names for long-running workers: RoadRunner, Swoole, queue consumers. The memo is now keyed on the app root and the setup instance it was built from, so a different config rebuilds and an identical one still hits the memo. Present since 1.0.1
- **The container retained every closure it was ever handed.** The mark that stops a wrapper being wrapped twice held its keys strongly and was never cleaned, so `set()`, `bind()`, `extend()`, `factory()` and `protect()` leaked their closures and everything each one captured. Overwriting one id 5000 times held 6.1 MB for a single live binding; it is 1.8 KB now
- **Two applications sharing the default cache directory served each other's resolved class names.** The cache dir defaults to the system temp dir, so `gacela-class-names.php` and `gacela-custom-services.php` were written under that one name whatever project they belonged to. Both filenames now carry the app-root hash the merged-config cache already used, and `cache:clear` removes the unscoped spelling too, so a file written before the upgrade cannot keep answering
- **`CacheWarmedEvent` reported skipped modules as failed**, so a listener alerting on `failedCount() > 0` fired on a successful deploy. A missing pillar class and one whose autoloading threw now count separately, `skippedCount()` reports the healthy one, and `cache:warm` gains a `Classes failed:` line
- **`make:module` and `make:file` failed on a brand-new project.** `FileContentIo::mkdir()` omitted the recursive flag
- **`Container` emitted PHP 8.5 deprecation notices on a core path.**
- **The in-memory copy of the file-backed caches survived `Gacela::resetCache()`.** Entries read from disk kept answering after a reset
- **`extendService()` on an id naming an autowirable class threw**, instead of scheduling the extension
- `Gacela::resetCache()` drops the memoized "this class does not exist" answers

### Deprecated

- Resolving a pillar from a `@method` docblock, or by scanning the caller's `use` statements, raises `E_USER_DEPRECATED`. Both are removed in 3.0. Declare it with `#[ServiceMap]`

### Removed (BREAKING)

- `AbstractDependencyProvider`. Extend `AbstractProvider` instead
- `GacelaConfig::addMappingInterface()`. Use `addBinding()`
- `DocBlockResolverAwareTrait`. Use `ServiceResolverAwareTrait`
- Internal `DependencyProviderResolver`, and the `AbstractFactory` dual-resolver path. `*DependencyProvider` classes are no longer auto-resolved. Rename them

### Documentation

- New `UPGRADE.md`: the 1.21 → 2.0 migration, ordered by how likely each change is to hit you. The PHP floor, the three renames, then static analysis
- New `docs/getting-a-dependency.md`: one primary path per intent, with the rest listed alongside the situation where each one is right

### Internal

- **`phpunit/phpunit` is `^12.5`, and `rector/rector` installs into `vendor-bin/rector/`** via `bamarni/composer-bin-plugin`. The two are one change: rector ships a composer `files` autoload that requires its own bundled `nikic/php-parser` once PHPUnit 12 is present, and this package requires `nikic/php-parser` directly for its PHPStan rules, so whichever loaded first the other redeclared `PhpParser\NodeVisitor`, a fatal thrown from the autoloader before the first test ran. Separate autoloaders keep the two copies apart. `composer install` still fetches it (`forward-command`), and the `rector`/`rectorrun` scripts and the Code style workflow point at the new path. The bump also unpins ~22 transitive packages that `phpunit 10.5` was holding back
- The PHPUnit 12 migration surfaced three things worth fixing rather than silencing. Two `SetupGacelaTest` cases compared closures with `assertEquals`, which only passed because PHPUnit 10's comparator looked no further than the type; they now run the extensions and assert the result, which pins the merge *order* too. Twenty-four `createMock()` calls with no configured expectations became `createStub()`. And `ClassNameFinderTest::test_rule_but_no_resolvable_types` described a call that never happens, so it now asserts the validator is never consulted
- Two coverage tests guard cache resets from both ends: `ResetCacheCoverageTest` checks that a declared reset is reached by `Gacela::resetCache()`, and `StaticStateCoverageTest` that every `static` property under `src/` is back at its declared default afterwards, or listed with a reason
- `ContainerForwardingCoverageTest` requires every public method of `Gacela\Container\Container` to be forwarded, or listed with its reason. Implementing `ContainerInterface` never gave this for free, since 1.x promised never to extend the interface: every capability since 1.0 landed on the concrete class, where an unforwarded method compiles fine and stays unreachable. The exemption list is empty now, `createScope()` having been its last entry
- `AttributeReadCoverageTest` requires every read of a non-`final` attribute to pass `ReflectionAttribute::IS_INSTANCEOF`. An attribute is left non-`final` precisely so it can be subclassed, and a reader naming the parent without the flag matches the parent and nothing else. That is how `Gacela\Framework\Attribute\Inject` was honoured by the container and by nothing else: the parameter showed as plain autowiring, and Symfony autowired it. What hid it is that the container's own three reads were already correct, and every test went through `Container::make()`. `debug:dependencies`, `debug:module`, `debug:container` and the Symfony bridge pass the flag now, each with a test that reads through the surface rather than the container
- `Gacela::resetCache()` clears the shared plan cache, so plans are shared *within* a bootstrap rather than across one. It deliberately does **not** call `Container::resetStaticCaches()`: that was tried, and cost `FileCacheBench` 11-17%, for memory rather than correctness
- `DocBlockResolverCache` is `ServiceResolverCache`. Nothing about it is docblock-specific, and every symbol it touches said so already (`CustomServicesPhpCache`, and the three `CustomServices*` events); the name now matches its counterpart, `ClassResolverCache`. Internal, so no migration
- The container's constructor-plan type aliases moved to `PlanRegistry`, which holds them, from `DependencyResolver`, which builds them. That symbol only exists from container 2.0.2, which is why the floor is `^2.0.2` and not `^2.0.1`
- `debug:container` reads `stats(): ContainerStats`, instead of the untyped `getStats()` array whose shape upstream excludes from BC
- Infection 0.34's `ReturnRemoval` mutator reads every early `return` as behaviour. Both jobs run `--show-mutations=max`, since the default caps the list at 20 and hid 13 of 33 escapes
- Raised the `nikic/php-parser` floor to `^5.4`: Psalm 6.16 reads `Property::$hooks`, which only exists from 5.4
- Refreshed the toolchain: `infection` `^0.29` → `^0.34`, plus phpstan and rector. `psalm/plugin-phpunit` stays on `^0.19`; `0.20` requires `psalm/psalm-plugin-api ^0.1`, which conflicts with `vimeo/psalm <7.0.0`, and Psalm 7 is still at `7.0.0-beta19`
- That rector refresh left `rector.php` naming `SetList::STRICT_BOOLEANS`, which 2.x removed, so `composer rector` and `composer fix` both died on an undefined constant and the entire ruleset went unapplied. Nothing caught it: rector was in neither `composer quality` nor any workflow. It is in both now, as `composer rectorrun`, alongside `phpstan-tests`, which was also configured and also never run in CI. Re-applying the ruleset touched 60 files, all internal; the only `src/` signature changes are nine `private static` methods becoming `private`. `composer fix` also ran `csfix` before `rector`, so rector's own output went unformatted and left the tree failing `csrun`. Reordered
- Six dead-code rules and `ReadOnlyPropertyRector` are bounded to `src/`. Fixtures are shaped on purpose, and dead-code removal reads that intent as waste: it stripped `stream_close()` and `stream_open()`'s by-ref `$openedPath` from a stream wrapper PHP calls by contract, emptied the fixtures named `EmptyConstructorService` and `UntypedAndUnionService`, and dropped the assignments keeping a benchmark's subject from being optimised away. `StringClassNameToClassConstantRector` is off for `CacheClearCommandTest`, whose docblock already said why it names an `@internal` class as a string
- `LevelSetList` deliberately stays at `UP_TO_PHP_81`, under the `>=8.3` floor. Going to 8.3 turns 60 changed files into 223, and what it adds is BC-hostile: `ReadOnlyClassRector` alone marks 103 classes `readonly`, which a non-readonly child may not extend, and that is every downstream `AbstractFacade`, `AbstractFactory`, `AbstractConfig` and `AbstractProvider`
- A root `gacela.php` scoping the console to `src`. Without it, `doctor` walked the whole repository and reported two errors on a clean checkout: `tests/` holds fixtures that are deliberately separate applications, several declaring their own pillar suffixes
- `symfony-bridge/composer.json` matches the root package it ships from
- Removed Scrutinizer. It duplicated PHPStan, Psalm and php-cs-fixer, which already gate every pull request

## [1.21.0](https://github.com/gacela-project/gacela/compare/1.20.0...1.21.0) - 2026-07-26

Static analysis now **types** the pillar accessors instead of suppressing them, and the console gained checks for mistakes that were previously silent. Both are worth having before you migrate to 2.0.

### Added

- `gacela init` scaffolds a project's `gacela.php`, the one file you had to copy from the docs before anything ran. Refuses to overwrite unless `--force`
- PHPStan **types** `getFacade()`/`getFactory()`/`getConfig()` from `#[ServiceMap]` instead of suppressing them. A suppressed call evaluated to `mixed`, which switched off checking of everything reached *through* the accessor. Nothing to configure beyond the existing `phpstan-gacela.neon` include; the suppression stays as a fallback for classes declaring neither `#[ServiceMap]` nor a `@method` docblock, and goes away in 2.0
- PHPStan types `getProvidedDependency(Foo::class)` as `Foo`, so the class-string form needs no hand-written `@var`. String keys stay `mixed`
- `FacadeInterfaceInSyncRule` reports public Facade methods missing from the Facade's own `*FacadeInterface`, drift that is invisible until someone reads both files, by which point the fix is breaking. Only fires for a facade that implements the interface named after it
- `doctor` reports pillar classes whose filename does not match the class. Pillars resolve by *filename* suffix, so migrating `AbstractDependencyProvider` means renaming `DependencyProvider.php` to `Provider.php` too; miss it and the module silently stops resolving
- `doctor --strict` exits non-zero on warnings as well as errors, so it can gate CI
- `debug:graph --check` exits non-zero on a module dependency cycle. `--allowed-cycles=file.json` records the ones a reviewer accepted, each with a mandatory `reason`, and an entry that no longer matches a real cycle fails just as loudly: an allow-list that outlives what it allows is a mute button. Without `--check` the command stays exit-code-neutral
- `debug:graph --compare-to=base-graph.json` diffs against a previously captured graph and reports the change as markdown with a mermaid diagram. Writes nothing when the graph is unchanged, so CI comments only when a pull request actually moves a boundary

### Changed

- `profile:report --format=json` and `debug:config` raise a `JsonException` instead of printing an empty value when their payload cannot be encoded
- `validate:config` attributes an unloadable binding class to that binding (`Could not resolve binding: <key> (<error>)`), instead of a separate "Could not check circular dependencies" line
- `debug:container <class>` no longer prints "Indentation shows dependency depth"; the container returns a flat list, so nothing was ever indented

### Documentation

- A Factory can declare its dependencies in its **constructor**: pillars resolve through the container, so autowiring applies to the Factory itself. This already worked and is now documented and tested
- `docs/rfc/0002` inventories every way to obtain a dependency (25 paths across 4 intents), as the basis for naming one primary path per intent in 2.0

## [1.20.0](https://github.com/gacela-project/gacela/compare/1.19.0...1.20.0) - 2026-07-25

### Added

- `AbstractFactory::make(class-string, params)` builds a domain object through the module container with autowiring, honouring `#[Inject]`/`#[Singleton]`/`#[Factory]`, with `params` overriding constructor arguments by name. Needs no bindings, so it works in a module with no Provider. Additive: `getProvidedDependency()` and hand-wired `create*()` are unchanged
- `make:module --minimal` (alias `--template=minimal`) scaffolds Facade and Factory only. Config and Provider are optional at runtime

### Changed

- `make:module`'s provider template is attribute-first, leading with a typed `#[Provides]` method. `provideModuleDependencies()` still works
- The `AbstractDependencyProvider` deprecation notice always fires now. It went through `trigger_deprecation()` and was skipped when `symfony/deprecation-contracts` was absent, which is most apps, since it is not a runtime dependency. **Expect to start seeing this notice**; migrate to `AbstractProvider`
- `GacelaConfig::addMappingInterface()` emits `E_USER_DEPRECATED`. Deprecated since 1.2.0 with no runtime signal until now. Use `addBinding()`, same arguments
- `make:module` and `make:file` throw when a generated file cannot be written. A read-only target or full disk previously printed success, exited `0`, and wrote nothing
- An unresolvable health check throws `HealthCheckNotResolvableException` instead of being skipped. A typo in `addHealthCheck(SomeCheck::class)` previously produced a report that looked healthy while the check never ran

### Removed

- `Gacela\Framework\Container\Locator::addSingleton()`: no production caller, and `Locator` is `@internal`. Seed through a `Container` plus `Locator::getInstance($container)`

### Fixed

- A module's `provideModuleDependencies()` no longer runs twice. Both provider resolvers share a normalized cache slot, so a modern Provider was registered once via `register()` and again directly, running non-idempotent provider bodies (counters, external registrations, logging) twice
- `validate:config` detects circular dependencies. It matched the exception message case-sensitively against the wrong casing, so the check never fired once and a cyclic configuration exited `0`. It now catches `CircularDependencyException` by type and prints the full `A -> B -> A` chain. **Pre-existing cycles will now fail validation (exit `1`)**, so expect CI to surface them on the first run. Other resolution failures, previously discarded silently, are reported as warnings

### Documentation

- New `docs/upgrading.md`: every 1.x deprecation with its replacement. Migrating off `AbstractDependencyProvider` also requires renaming `DependencyProvider.php` to `Provider.php`; pillars resolve by filename suffix, so renaming only the class leaves the module unresolvable
- Documented `make()` and attribute-first module DI in `docs/container-configuration.md`, and the optional Config/Provider pillars in `docs/getting-started.md`

### Internal

- Mutation testing runs in CI. `infection.json5` had required an MSI of 100 for a while but no workflow ran it, so the score had drifted below the bar

## [1.19.0](https://github.com/gacela-project/gacela/compare/1.18.0...1.19.0) - 2026-07-23

### Added

- `GacelaConfig::addBindingIf(key, value)`: register a binding only when the key is not already bound, so plugins can ship an overridable default (register-unless-overridden)

### Changed

- Confirmed PHP 8.5 support by adding it to the CI test matrix (the `>=8.1` requirement already permitted it)

### Fixed

- The opcache preload script (`resources/gacela-preload.php`) now requires PHP 8.1, matching the framework's `>=8.1`, instead of advertising and guarding an obsolete PHP 7.4 floor
- Health-check resolution no longer swallows container errors: a registered check whose container resolution throws now surfaces the real exception instead of silently falling back to a default instance and hiding the misconfiguration

### Documentation

- New `docs/production-performance.md`: a single checklist for running Gacela fast in production (file cache, `cache:warm`, opcache preload, autoloader optimisation, disabling unused event listeners, cross-request `#[Cacheable]` storage, `GACELA_CACHE_DIR`)
- Corrected the `#[Cacheable]` backtrace-cost note (measured ~0.08 µs/call on a warm hit, not 1–5 µs) and now recommend explicit `$method`/`$args` as the pattern for hot, cheap methods; added `CacheableBench` to guard the delta

## [1.18.0](https://github.com/gacela-project/gacela/compare/1.17.0...1.18.0) - 2026-07-20

### Added

- Framework lifecycle events, zero-cost when nothing listens: `GacelaBootstrapStarted`/`GacelaBootstrapFinished`, `ConfigInitialized`/`ConfigKeyRead`/`ConfigKeyNotFound`, `ServiceResolved` (once per id), `BindingRegistered`, `ProviderRegistered`, `CacheCleared`, `CacheWarmed`
- `Gacela\Framework\Testing\GacelaTestCase`: bootstrap isolation per test, config overrides, and event-backed assertions: `assertServiceResolved()`, `assertBindingRegistered()`, `recordedGacelaEventsOf()`
- Typed config accessors on `Config`/`AbstractConfig`: `getString()`, `getInt()`, `getFloat()`, `getBool()`, `getArray()`: concrete return types, `null` default means required, wrong type throws instead of coercing (int→float widening allowed); faster than `get()` + a manual cast
- Scalar contextual bindings: `$config->when(X)->needs('$paramName')->give(30)`
- `ArrayAccess` on the main container: `$container[Id::class]`, `isset`, assignment, `unset`
- `debug:module <Name>`: resolved Facade/Factory/Config/Provider, bindings, and dependency tree (`--json`, `--tree`)
- `debug:graph`: whole-app module dependency graph (`--format=text|mermaid|graphviz|json`)
- `make:module --template=service [--with-tests]`: scaffolds a module that runs out of the box: four pillars plus a `Domain` service, optionally with a `GacelaTestCase`-based facade test
- `CrossModuleViaFacadeRule`: optional `sharedNamespaces` allowlist for shared kernels

### Changed

- Bumped `gacela-project/container` to `^0.10.0`. It fixes transient resolutions sharing child instances; uncached construction gets slower (sub-microsecond per resolve), while Gacela's steady-state paths are unaffected because resolved classes are instance-cached
- Event dispatch is zero-cost when nothing listens (~20% faster warm resolves). BC note: custom `EventDispatcherInterface` implementations must add `hasListeners()`

### Fixed

- `APP_ENV` is read from a single source for both the env-suffixed config files and the merged-config cache key, so they can no longer disagree mid-process
- `ConfigLoader`'s read cache is keyed by reader and path: the same file under two readers no longer shares a cache entry
- `Gacela::resetCache()` also clears the glob cache, so config files added or removed on disk are seen by the next bootstrap in the same process
- `ProviderRegisteredEvent` no longer fires twice for a modern `AbstractProvider`
- `Config::getEventDispatcher()` returns a no-op dispatcher before bootstrap instead of throwing
- Re-bootstrapping rebuilds the event dispatcher; listeners from a previous bootstrap no longer leak
- The merged-config cache filename embeds an app-root hash: apps sharing a cache directory no longer read each other's config (old files are ignored and removed by `cache:clear`)

### Documentation

- New `docs/events.md` (dispatch model, event catalog, listener cookbook) and `docs/testing.md` (`GacelaTestCase`, `ContainerFixture`)
- Module boundaries in `docs/static-analysis.md`, config precedence in `docs/getting-started.md`, scalar bindings and the `#[Singleton]`/`#[Factory]` attributes in `docs/container-configuration.md`

## [1.17.0](https://github.com/gacela-project/gacela/compare/1.16.0...1.17.0) - 2026-07-18

### Added

- `FileCache::writeContentsAtomically(string $file, string $content): bool` atomically writes pre-rendered content with the same guarantees as `writeAtomically()`, which now wraps it

### Changed

- `AbstractFactory::singleton()` and `CacheableTrait::cached()` are generic (`@template T`), so static analysis infers the return type instead of `mixed`
- `AbstractProvider::register()` is `final`; overriding it silently disabled `#[Provides]` scanning. Use `provideModuleDependencies()`
- Class resolvers share one `Container` built once from the global bindings, instead of rebuilding one per resolver type. Reset with `Gacela::resetCache()`
- `Gacela::bootstrap()` batches file-cache writes into a single atomic write per cache file, instead of one full-file rewrite per newly discovered key
- `validate:config` no longer prints the no-op "Checking configuration paths..." placeholder section

### Fixed

- Contextual bindings (`$config->when(X)->needs(Y)->give(Z)`) apply when resolving Gacela classes (factories, configs, providers); the global binding always won before
- Health checks registered in `gacela.php` are no longer wiped when a project also ships `gacela-{APP_ENV}.php`; checks from the default and env config files accumulate
- `bin/gacela` exits 1 and writes to STDERR on every failure path (missing autoload, missing `symfony/console`, bootstrap failure, any `Throwable`), instead of exiting 0/255 with a raw stack trace
- `cache:clear` is registered in the console; it shipped in 1.13.0 but was never wired in, and it also removes the custom-services cache file (`gacela-custom-services.php`). Every cache-clear path deletes through one guarded helper that tolerates a missing file and invalidates opcache, so stale cache files no longer survive a clear
- `cache:warm` pre-warms attributes again (it called a non-existent method and swallowed the `Error`), reports module-discovery and per-class failures instead of hiding them, skips only the failing module when a facade resolution throws, and anchors its test filter on `\Test\`/`\Tests\` segments, so `TestimonialFacade` is no longer skipped
- `Config` no longer re-runs the full `init()` on every access when the merged config is empty; initialization is tracked with a flag
- Resolving a deprecated `AbstractDependencyProvider` no longer fatals without `symfony/deprecation-contracts`; the `trigger_deprecation()` call is guarded
- `bin/gacela --version` no longer drifts after releases; the version is derived at runtime from Composer metadata via `Gacela::version()`
- Calling an undocumented method through the resolver traits throws `MissingClassDefinitionException`, instead of silently resolving to the caller's first `use` import
- `debug:container --stats` shows statistics when combined with a class argument; the flag was registered but never read
- `list:modules` prints `No modules match filter "..."` when nothing matches, instead of an empty table or no output
- `getExternalService()` no longer misreports a service registered under the key `'0'` as `Available keys: none`

### Removed

- `cache:warm --parallel` and `ParallelModuleWarmer`: warming is CPU-bound, so it matched sequential warming. Use `cache:warm`
- `Gacela\Framework\Event\ClassResolver\GenericEvent`: dead code, never dispatched
- `GacelaFileCache::isEnabledFromCacheConfig()`: dead code, use `GacelaFileCache::isEnabled()`

### Documentation

- `docs/module-health-checks.md` documents `GacelaConfig::addHealthCheck()` and how checks surface in `bin/gacela doctor`
- `profile:report` help no longer claims operations are "automatically tracked"; it shows a manual `Profiler::start()`/`stop()` example
- `validate:config` help no longer implies a missing `gacela.php` is flagged; the file is optional

## [1.16.0](https://github.com/gacela-project/gacela/compare/1.15.0...1.16.0) - 2026-07-15

### Fixed

- File caches degrade gracefully in read-only environments instead of fataling the bootstrap with `Directory "..." was not created`: the class-resolver caches fall back to in-memory resolution, the merged-config auto-warm becomes a no-op, and cache writes never throw or emit raw PHP warnings. Pre-warmed cache files inside a read-only directory stay readable, so warm-at-build/run-read-only deployments keep their cache hits

### Added

- `WritableDirectory::isUsable()` answers whether a directory can hold cache files (creating it when missing), memoized per directory
- `FileCache::isPersistent()` reports whether entries reach disk or only live in memory; `FileCache::writeAtomically()` returns whether the file was written

## [1.15.0](https://github.com/gacela-project/gacela/compare/1.14.4...1.15.0) - 2026-06-05

### Added

- `GacelaConfig::addLazy()` registers lazy-loaded services that are only instantiated on first access, deferring expensive service creation to improve startup performance
- `debug:config` console command prints the effective merged configuration (optionally filtered by a key substring), plus a `Config::getAllValues()` accessor
- Class-resolution failures now list the exact class-name candidates that were tried, making naming-convention and namespace mismatches easier to diagnose

### Changed

- Merged config cache now auto-warms on miss: when file cache is enabled (`GacelaConfig::enableFileCache()`), the first bootstrap persists the merged config so subsequent bootstraps skip globbing and parsing configuration files, with no manual `cache:warm` required
- Bump `gacela-project/container` to `^0.8.1` for PHP 8.5 compatibility (removes deprecated `SplObjectStorage::attach()`/`detach()` usage)

## [1.14.4](https://github.com/gacela-project/gacela/compare/1.14.3...1.14.4) - 2026-04-20

### Added

- Windows support: `windows-latest` now part of the CI matrix

### Fixed

- Cache-dir resolution on Windows (drive-letter regex, separator handling)
- Platform-independent exception messages in `ClassResolverExceptionTrait`
- `FileCache` normalizes its directory input (trim, fold separators, preserve UNC, strip embedded Windows absolute path)

## [1.14.3](https://github.com/gacela-project/gacela/compare/1.14.2...1.14.3) - 2026-04-17

### Changed

- Upgrade to PHPStan 2.x (`phpstan/phpstan ^2.0`, `phpstan/phpstan-strict-rules ^2.0`) and Rector 2.x. Built-in Gacela PHPStan rules migrated to the 2.x rule API (`RuleErrorBuilder`, `getParents()`).

## [1.14.2](https://github.com/gacela-project/gacela/compare/1.14.1...1.14.2) - 2026-04-17

### Added

- `GacelaConfig::setAppModulePaths()` to scope module discovery to specific directories

### Fixed

- `list:modules` / `debug:modules` no longer warn on top-level dotfile PHP configs
- `validate:config` stays silent when `gacela.php` is missing (file is optional)

## [1.14.1](https://github.com/gacela-project/gacela/compare/1.14.0...1.14.1) - 2026-04-16

### Fixed

- Correct CLI version in `bin/gacela` (was still showing 1.13.0 in 1.14.0 tag)

## [1.14.0](https://github.com/gacela-project/gacela/compare/1.13.0...1.14.0) - 2026-04-16

### Added

- `CacheableTrait` in `AbstractFacade`, so facades can use `#[Cacheable]` out of the box
- `#[Inject]` constructor-parameter attribute with optional `implementation` override; `debug:dependencies` surfaces it
- `gacela/symfony-bridge`: `GacelaInjectCompilerPass` routes `#[Inject]` parameters through Gacela's container in Symfony apps
- `#[Provides('ID')]` attribute for declarative provider registration
- `FileCache<T>` typed file-backed cache with TTL, batching, and atomic writes
- `ScopedCache` decorator with dependency graph, cascading invalidation, and cycle detection
- `GacelaConfig::addHandlerRegistry()` for provider-registered dispatch tables
- `GacelaConfig::addHealthCheck()` for provider-based health checks
- `ContainerFixture` testing trait for PHPUnit container isolation

### Changed

- `CacheableTrait::cached()` infers method and args from the caller automatically
- `#[Cacheable]` storage is pluggable via `CacheStorageInterface`; supports per-method TTL overrides and `{N}` key placeholders
- `MergedConfigCache` uses `FileCache::writeAtomically()` for atomic writes

### Fixed

- `ResolvableType::fromClassName()` now uses `str_ends_with` to correctly match suffix types (e.g. `FacadeFactory` no longer misresolves as `Facade`)
- `AllAppModulesFinder::buildClassName()` handles filenames with a leading dot correctly
- `GacelaConfig::getExternalService()` throws `InvalidArgumentException` on missing key instead of silently returning null

### Performance

- `#[Cacheable]` hot path: memoized reflection, miss sentinel, scalar-key fast-path

## [1.13.0](https://github.com/gacela-project/gacela/compare/1.12.0...1.13.0) - 2026-04-15

### Added

#### Commands

- `cache:clear` removes all Gacela cache files
- `cache:warm --parallel` warms in parallel via PHP 8.1 Fibers, up to 5× faster
- `cache:warm --attributes` pre-scans and caches `#[ServiceMap]` attributes
- `debug:dependencies <class|file>` inspects a class's constructor and reports each parameter's resolvability through the container: bound → target, autowirable, has default, or unresolvable with a reason. Takes a fully qualified class name or a path to the file declaring it
- `debug:modules [filter]` walks every discovered module and inspects the constructor of each pillar, grouped by module with per-pillar resolvable/unresolvable counts (`--detail` shows every parameter). Complements `list:modules` (structural view) and `debug:dependencies` (single-class deep dive)
- `doctor` aggregates environmental and wiring health checks (cache staleness, suffix mismatches) with per-check remediation hints
- `profile:report` generates and analyzes performance reports

#### Dependency injection

- Contextual bindings via `GacelaConfig::when()`
- Service aliases via `GacelaConfig::addAlias()`
- Protected services via `GacelaConfig::addProtected()`
- `Gacela::getRequired()` and `Locator::getRequired()` throw `ServiceNotFoundException` instead of returning null

#### Facades

- `#[Cacheable]` attribute and `CacheableTrait` for automatic facade-method result caching with TTL

#### Observability

- `Profiler` for performance profiling and bottleneck detection
- Custom per-module health checks via `ModuleHealthCheckInterface`, `HealthChecker`, `HealthStatus` (OK / WARNING / ERROR / CRITICAL), and `HealthCheckReport`

### Changed

- Exception messages include did-you-mean suggestions and actionable examples via `ErrorSuggestionHelper`
- `Locator::getRequired()` passes the container's registered services and bindings to `ServiceNotFoundException`, so a typo'd service gets those suggestions
- `validate:config` reports binding-mismatch warnings with the expected interface/class, the actual type chain of the bound value, and a fix hint; interface-keyed bindings are checked too, previously skipped

### Performance

- Persist the merged file-based config to disk via `MergedConfigCache`, so bootstraps skip globbing and parsing configuration files. Produced by `cache:warm`, removed by `cache:clear`, keyed per `APP_ENV`
- `cache:warm` pre-populates the `ClassNamePhpCache` by running Gacela's resolvers against each module's Facade, so first requests skip the cold `namespaces × rules × types × class_exists` lookup in `ClassNameFinder`
- `ClassValidator` memoizes `class_exists()` results, so repeated candidate lookups reuse the autoloader probe within a request
- `DocBlockResolver` and `CacheWarmService` share `ReflectionClass` instances through a `ReflectionClassPool`
- `cache:warm` batches `AbstractPhpFileCache` writes via new `beginBatch()`/`commitBatch()` and flushes with an atomic `rename()`, so one file write replaces the previous _N modules × 4 resolvers_ full-file rewrites, and an interrupted warm cannot leave a half-written cache file

### Documentation

- Trimmed README and docs for clarity; added `docs/README.md` as a navigable index

## [1.12.0](https://github.com/gacela-project/gacela/compare/1.11.0...1.12.0) - 2025-11-09

- Renamed `DocBlockResolver` to `ServiceResolver` to better reflect its purpose
- Added `ServiceResolverAwareTrait` with caching improvements; will replace `DocBlockResolverAwareTrait`
- Introduced the `#[ServiceMap]` attribute as the preferred service binding instead of `DocBlock`
- Added `cache:warm` command to pre-resolve module classes for optimal production performance
- Added `validate:config` command to validate Gacela configuration for errors and best practices
- Added opcache preload script for 20-30% performance boost in production
- Added suppressions to `phpstan-gacela.neon` and `psalm-gacela.xml` for dynamic resolution
- Improved error messages with actionable suggestions and examples
- Added `GacelaConfig::addFactory()` to register factory services that create new instances on each resolution
- Added module-boundary PHPStan rules to `phpstan-gacela.neon`:
  - `FacadeOnlyDelegatesRule`: Facade methods must only delegate to `$this->getFactory()`, `getConfig()`, or `getProvider()`
  - `FactoryDoesNotCallFacadeRule`: Factories must not instantiate Facades or call `$this->getFacade()`
  - `CrossModuleViaFacadeRule` (opt-in): cross-module references (new/static call/const fetch) must go through a `*Facade`

## [1.11.0](https://github.com/gacela-project/gacela/compare/1.10.0...1.11.0) - 2025-10-12

- Add `phpstan-gacela.neon` for reusable PHPStan rules enforcing Gacela naming conventions (Facade, Factory, Provider, Config)
- Drop static facade magic methods; call `$facade->getFactory()` directly
- Improve PHPStan generic type support
  - Replace `@method` annotations with `@extends` for better type inference
- Improve `SetupGacela`; extract `PropertyChangeTracker` and `SetupGacelaProperties`
- Run CI tests with PHP 8.4

## [1.10.0](https://github.com/gacela-project/gacela/compare/1.9.1...1.10.0) - 2025-08-02

- Fix default cache dir
- Improve internal `AnonymousGlobal::getByKey()`
- Add internal cache on `PathFinder` and `GlobalKey`
- Added factory instance caching via new `singleton()` helper

## [1.9.1](https://github.com/gacela-project/gacela/compare/1.9.0...1.9.1) - 2024-12-12

- Better compatibility with PHP 8.4

## [1.9.0](https://github.com/gacela-project/gacela/compare/1.8.1...1.9.0) - 2024-12-01

- Compatibility with PHP 8.4
- Added `GACELA_CACHE_DIR` env variable to override where to place the cache files
- Added `RELEASE.md` docs

## [1.8.1](https://github.com/gacela-project/gacela/compare/1.8.0...1.8.1) - 2024-11-09

- Internal optimizations

## [1.8.0](https://github.com/gacela-project/gacela/compare/1.7.1...1.8.0) - 2024-08-17

- Moved `./gacela` script to `bin/` directory
- Fixed disable event listeners
- Added `Gacela::addGlobal()`
- Added `Gacela::overrideExistingResolvedClass()`
- Deprecated `AbstractDependencyProvider` in favor of `AbstractProvider`

## [1.7.1](https://github.com/gacela-project/gacela/compare/1.7.0...1.7.1) - 2024-04-16

- Keep packages sorted in composer.json
- Added `ergebnis/composer-normalize`
- Added `rector`

## [1.7.0](https://github.com/gacela-project/gacela/compare/1.6.0...1.7.0) - 2023-12-21

- Change min PHP support for `PHP>=8.1`

## [1.6.0](https://github.com/gacela-project/gacela/compare/1.5.0...1.6.0) - 2023-10-15

- Fixed combining event listeners from different `SetupGacela` objects
- Removed `ConfigNotFoundException`
- Simplify `FactoryResolverAwareTrait`
- Refactor `SetupGacela` and `FactoryResolver`

## [1.5.0](https://github.com/gacela-project/gacela/compare/1.4.0...1.5.0) - 2023-07-01

- Added command `gacela list:modules [--detailed|-d]`
- Fixed Windows support

## [1.4.0](https://github.com/gacela-project/gacela/compare/1.3.0...1.4.0) - 2023-05-20

- Added `Gacela::rootDir()`
- Added `GacelaConfig::enableFileCache()`
- Added plugins as callable
    - `GacelaConfig::addPlugin(string|callable)`
- Rename `addExtendConfig()` to `extendGacelaConfig()` in `GacelaConfig`
- Removed deprecated `withPhpConfigDefault()`

## [1.3.0](https://github.com/gacela-project/gacela/compare/1.2.0...1.3.0) - 2023-05-08

- Deleted `PluginInterface`
  - A plugin can be any class that implements `__invoke()`
- Added `GacelaConfig::addExtendConfig()`
- Remove the deprecated methods `setFileCacheEnabled()` & `setFileCacheDirectory()`

## [1.2.0](https://github.com/gacela-project/gacela/compare/1.1.1...1.2.0) - 2023-04-29

- Unify `setFileCacheEnabled` and `setFileCacheDirectory` into one single method: `setFileCache(bool $enabled, string $dir)`. Deprecated the former methods
- Rename dependency; from `resolver` to `container`.
- Moved the current `Container` logic to the decoupled `container` dependency
- Add "plugins" to run right after the `Gacela::bootstrap()`
- Deprecated `addMappingInterface()` in favor of `addBinding()`

## [1.1.1](https://github.com/gacela-project/gacela/compare/1.1.0...1.1.1) - 2023-04-19

- Deprecate `withPhpConfigDefault()` in favor of `defaultPhpConfig()`
- Extract the dependency resolver logic into a different repo `gacela-project/resolver`

## [1.1.0](https://github.com/gacela-project/gacela/compare/1.0.1...1.1.0) - 2023-03-21

- Allow using static facade methods
  - Enabled calling `::getFactory()` from a static context
- ResetInMemoryCache also from anonymous globals and factory containers

## [1.0.1](https://github.com/gacela-project/gacela/compare/1.0.0...1.0.1) - 2023-03-12

- Normalise internal events' `toString()`
- Bugfix Register only once specific events on bootstrap

## [1.0.0](https://github.com/gacela-project/gacela/compare/0.32.0...1.0.0) - 2023-01-01

- Allow extending raw arrays as services
- The Locator cannot resolve any more interface classes only because of the `Interface` suffix in their name
- Drop support for PHP 7.4

## [0.32.0](https://github.com/gacela-project/gacela/compare/0.31.0...0.32.0) - 2022-11-24

- Froze a "Container service" after its first usage with `get()`
- Added `Container::protect(service)`

## [0.31.0](https://github.com/gacela-project/gacela/compare/0.30.1...0.31.0) - 2022-11-15

- Added `Container::factory(service)`
- Added `Container::extend(id, service)`
- Added `GacelaConfig::extendService(id, service)`

## [0.30.1](https://github.com/gacela-project/gacela/compare/0.30.0...0.30.1) - 2022-11-09

- Fixed `DocBlockResolver` resolvableType
- Fixed `DocBlockResolverAwareTrait` cache

## [0.30.0](https://github.com/gacela-project/gacela/compare/0.29.0...0.30.0) - 2022-11-07

- Allow combine and override different `GacelaConfig` from project level
- Added internal events for the `ClassResolver\Cache` scope
- Fixed `PhpFileCache` bug

## [0.29.0](https://github.com/gacela-project/gacela/compare/0.28.0...0.29.0) - 2022-11-02

- Added `GacelaConfig::registerSpecificListener(event, listener)`
- Added `GacelaConfig::registerGenericListener(listener)`

## [0.28.0](https://github.com/gacela-project/gacela/compare/0.27.0...0.28.0) - 2022-10-27

- Add file cache for resolved classes
- Remove profiler, because it does the same as the file cache system under the hood

## [0.27.0](https://github.com/gacela-project/gacela/compare/0.26.0...0.27.0) - 2022-10-12

- Read autoload-dev psr-4 namespaces for gacela make commands
- Cache default resolved gacela class
- Allow optional project namespace on class name finder rules

## [0.26.0](https://github.com/gacela-project/gacela/compare/0.25.0...0.26.0) - 2022-10-01

- Added new feature: gacela file profiler (disabled by default)
- Removed gacela file cache. Instead, use InMemoryCache always
- Removed `gacela cache:clear` command

## [0.25.0](https://github.com/gacela-project/gacela/compare/0.24.0...0.25.0) - 2022-09-18

- Removed deprecated `SetupGacelaInterface` from `gacela.php`
- Allow using abstracts Factory and Config by default
- Create `gacela cache:clear` command
- Process configFn from appRootDir if exists, and it wasn't defined on bootstrap

## [0.24.0](https://github.com/gacela-project/gacela/compare/0.23.1...0.24.0) - 2022-07-23

- Change cache default directory to `.gacela/cache`
- Added project namespaces
  - `GacelaConfig::setProjectNamespaces(array)` to be able to resolve gacela classes with priorities
- Added gacela configuration for different environments
- Allow adding config key-values from GacelaConfig
  - `GacelaConfig::addAppConfigKeyValue(string, mixed)`
  - `GacelaConfig::addAppConfigKeyValues( array<string, mixed> )`
- When cache is disabled on bootstrap, Gacela won't generate `*.cache` files

## [0.23.1](https://github.com/gacela-project/gacela/compare/0.23.0...0.23.1) - 2022-06-25

- Fix `setCacheDirectory()` with nested dir levels

## [0.23.0](https://github.com/gacela-project/gacela/compare/0.22.0...0.23.0) - 2022-06-24

- Group gacela cache files inside a `cache/` directory
- Allow enabling/disabling cache files from the project config files
- Added `setCacheDirectory()` to `GacelaConfig`
- Added `vendor/bin/gacela` script
- Add `.editorconfig` & `.gitattributes` files
- Ignore `composer.lock`

## [0.22.0](https://github.com/gacela-project/gacela/compare/0.21.0...0.22.0) - 2022-06-10

- Added a (file) cache layer
  - for class-names to their resolvable-type (in a file: `.gacela-class-names.cache`)
  - for custom-services to their resolvable-class (in a file: `.custom-services.cache`)
- Delete unnecessary Backtrace for exceptions
- Rename resetCache() to setCacheEnabled() from `GacelaConfig`

## [0.21.0](https://github.com/gacela-project/gacela/compare/0.20.0...0.21.0) - 2022-05-29

- Allow only a `Closure(GacelaConfig):void` object to 2nd parameter type of `Gacela::bootstrap()`
- Add new key Gacela configuration key: `GacelaConfig::setResetCache(bool)`

## [0.20.0](https://github.com/gacela-project/gacela/compare/0.19.0...0.20.0) - 2022-05-27

- Add `GacelaConfig::withPhpConfigDefault()`
- Allow gacela anon-classes using parent methods
- Define local pattern php config default
- Add `AbstractClassResolver::resetCache()`

## [0.19.0](https://github.com/gacela-project/gacela/compare/0.18.1...0.19.0) - 2022-05-19

- Removed bin/gacela util from this repo
  - CodeGenerator moved to its own repo: `gacela-project/gacela-cli`

## [0.18.1](https://github.com/gacela-project/gacela/compare/0.18.0...0.18.1) - 2022-05-15

- Bugfix SetupGacela using proper method from parent class

## [0.18.0](https://github.com/gacela-project/gacela/compare/0.17.2...0.18.0) - 2022-05-14

- Removed default config path from config/*.php to empty
- Added allow gacela.php using a callable with GacelaConfig arg
- Moved namespace from Setup to Bootstrap (affecting SetupGacela)
  - Deprecated Setup namespace in favor of Bootstrap
- Remove deprecated `globalServices()` method
- Deprecate SetupGacelaInterface from gacela.php and `Gacela::bootstrap()`. Use callable(GacelaConfig) instead

## [0.17.2](https://github.com/gacela-project/gacela/compare/0.17.1...0.17.2) - 2022-05-02

- Ensure GLOB_BRACE constant is defined for Alpine and Solaris OS

## [0.17.1](https://github.com/gacela-project/gacela/compare/0.17.0...0.17.1) - 2022-05-02

- Removing illegal c-char from filename

## [0.17.0](https://github.com/gacela-project/gacela/compare/0.16.0...0.17.0) - 2022-04-29

- Added DocBlockResolverAwareTrait
- Deprecated FacadeResolverAwareTrait in favor of DocBlockResolverAwareTrait
- Removed deprecated setup as array in `Gacela::bootstrap()`
- Allow overriding Gacela resolvable Facade type

## [0.16.0](https://github.com/gacela-project/gacela/compare/0.15.0...0.16.0) - 2022-04-14

- Combine gacela file and bootstrap setup
- Rename the concept of GlobalServices to ExternalServices
- Make the Facade accessible from module-internal sub-folders
- Allow to return an instance of SetupGacela on gacela.php

## [0.15.0](https://github.com/gacela-project/gacela/compare/0.14.0...0.15.0) - 2022-03-26

- Updated ClassInfo improve performance adding cache
- Renamed GlobalServices to Setup
- Added SetupGacela to replace AbstractConfigGacela
- Added support for dark mode logo

## [0.14.0](https://github.com/gacela-project/gacela/compare/0.13.0...0.14.0) - 2022-03-14

- Updated from protected to public the `getAppRootDir()` from `AbstractConfig`
- Updated `AbstractConfigGacela` to use builders instead of returning arrays

## [0.13.0](https://github.com/gacela-project/gacela/compare/0.12.0...0.13.0) - 2022-03-01

- Added allow defining a config reader as class-string too
- Moved the "config readers" next to their config item itself
  - Performance improvement specially when using different config readers in the same project
- Added OverrideResolvableTypes feature
  - Allow overriding Gacela resolvable types (Factory, Config, DependencyProvider)
- Removed deprecated methods `getApplicationRootDir()` & `setApplicationRootDir()` from Config
  - Use `getAppRootDir()` & `setAppRootDir()` instead
- Deprecated and removed `CustomService` feature. Use `MappingInterfaces` feature instead
  - Why? Too much magic

## [0.12.0](https://github.com/gacela-project/gacela/compare/0.11.0...0.12.0) - 2022-02-13

- Added `getAppRootDir()` to AbstractConfig
- Added `APP_ENV` environment key, to define different config files on different environments
- Added `'config-readers'` key in the globalServices and `gacela.php`
- Added `'custom-services-location'` key in the globalServices and `gacela.php`
  - Define namespaces (relative to a module) where Gacela should check for custom services that will be auto-resolved
- Deprecated `getApplicationRootDir()` from Config. Use `getAppRootDir()` instead
- Removed `EnvConfigReader` from `gacela-project/gacela`
  - If you want to read `.env` values, you should require `gacela-project/gacela-env-config-reader`

## [0.11.0](https://github.com/gacela-project/gacela/compare/0.10.0...0.11.0) - 2022-01-18

- Deleted deprecated array config in `gacela.php`
- Allow `null` as default config value
- The globalServices are passed into `mappingInterfaces()` and not as constructor argument

## [0.10.0](https://github.com/gacela-project/gacela/compare/0.9.0...0.10.0) - 2021-10-04

- Allow setup custom config from `Gacela::bootstrap()` directly

## [0.9.0](https://github.com/gacela-project/gacela/compare/0.8.0...0.9.0) - 2021-08-27

- Allow return JsonSerializable objects in PHP config files

## [0.8.0](https://github.com/gacela-project/gacela/compare/0.7.0...0.8.0) - 2021-08-16

- Updated `gacela.php` config file:
  - returning a simple array has been deprecated
  - an anonymous function that creates an anonymous class that extends from AbstractConfigGacela should be used
- Remove deprecated `gacela.json` config file

## [0.7.0](https://github.com/gacela-project/gacela/compare/0.6.0...0.7.0) - 2021-08-07

- Improve the flexibility from the ConfigReaders
- Deprecated `gacela.json` config file, in favor of `gacela.php`
- Added 'mapping-interfaces' key to `gacela.php`
- Added autowiring for Factory dependencies

## [0.6.0](https://github.com/gacela-project/gacela/compare/0.5.0...0.6.0) - 2021-07-27

- Added `AbstractClassResolver::overrideExistingResolvedClass()`
- Locator uses `AbstractClassResolver::getGlobalInstance()` before creating a new instance
- Unify the cacheKey using `GlobalKey`

## [0.5.0](https://github.com/gacela-project/gacela/compare/0.4.0...0.5.0) - 2021-07-19

- `Config::setConfigReaders()` create a new config instance singleton
- Added `AbstractClassResolver::addAnonymousGlobal()` you can now use anonymous classes
- Added matrix for the GitHub CI for diff PHP versions (7.4,8.0), and diff OS (mac,linux,windows)

## [0.4.0](https://github.com/gacela-project/gacela/compare/0.3.0...0.4.0) - 2021-07-10

- Allow multiple (and different) config files defined in `gacela.json`
- Make extensible the Config Readers

## [0.3.0](https://github.com/gacela-project/gacela/compare/0.2.0...0.3.0) - 2021-07-04

- Allow using config php and env files defined in `gacela.json`
- Use long name by default in the generator code commands. Optional short names

## [0.2.0](https://github.com/gacela-project/gacela/compare/0.1.0...0.2.0) - 2021-04-27

- Added CodeGenerator
- Refactoring Config reading all php files from config directory

## [0.1.0](https://github.com/gacela-project/gacela/compare/690484441389a2d3bd921ab7f278c6d945f50cac...0.1.0) - 2021-04-02

- Added Facade, Factory, Config and DependencyProvider basic functionality
- Provide documentation for each of these concepts with examples
