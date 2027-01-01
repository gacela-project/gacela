# Static Analysis

Gacela ships rules that check its conventions, for PHPStan and for Psalm: a Facade only delegates, a Factory wires its own module, one module reaches another only through its Facade. Both analysers run the same checks.

## Setup

### PHPStan

With [phpstan/extension-installer](https://github.com/phpstan/extension-installer) there is nothing to do. To turn it off for Gacela only:

```json
{
    "extra": {
        "phpstan/extension-installer": {
            "ignore": ["gacela-project/gacela"]
        }
    }
}
```

Without the installer, include it yourself:

```neon
includes:
    - vendor/gacela-project/gacela/phpstan-gacela.neon
```

### Psalm

```xml
<?xml version="1.0"?>
<psalm xmlns="https://getpsalm.org/schema/config">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>

    <plugins>
        <pluginClass class="Gacela\Psalm\Plugin"/>
    </plugins>
</psalm>
```

The plugin is all you need. If you followed an older version of this page, remove two things from your `psalm.xml`:

- The `InvalidArgument` suppression for `src`. It hides real mistakes in your own code. If Psalm then reports an argument that comes from `$this->getConfig()` or `$this->getFactory()`, [name the pillar](#typed-pillars).
- The include of `psalm-gacela.xml`. It hides calls to an accessor that neither `#[ServiceMap]` nor `@method` declares. Keep it only while you still have such classes: 3.0 removes the file.

## What is checked

Each rule has its own PHPStan identifier and Psalm issue, so you can turn off one alone.

| Check | PHPStan identifier | Psalm issue | |
|---|---|---|---|
| `*Facade`/`*Factory`/`*Provider`/`*Config` extends its pillar base | `gacela.suffixExtends` | `GacelaSuffixExtends` | on |
| A Facade method only delegates | `gacela.facadeOnlyDelegates` | `GacelaFacadeOnlyDelegates` | on |
| A `#[Cacheable]` key mentions the arguments | `gacela.cacheableKeyIgnoresArguments` | `GacelaCacheableKeyIgnoresArguments` | on |
| A `#[Cacheable]` method reaches `$this->cached()` | `gacela.cacheableWithoutCachedCall` | `GacelaCacheableWithoutCachedCall` | on |
| A Factory does not `new` a Facade | `gacela.factoryInstantiatesFacade` | `GacelaFacadeInstantiation` | on |
| A Factory does not call `$this->getFacade()` | `gacela.factoryCallsGetFacade` | `GacelaFactoryFacadeAccess` | on |
| A Facade's public methods are in its `*FacadeInterface` | `gacela.facadeInterfaceDrift` | `GacelaFacadeInterfaceDrift` | on |
| A cross-module reference the source **names** | `gacela.crossModuleWithoutFacade` | `GacelaCrossModuleAccess` | opt-in |
| A cross-module call the source does **not** name | `gacela.crossModuleMethodCall` | `GacelaCrossModuleMethodCall` | opt-in |
| A property of another module's object, read or written | `gacela.crossModulePropertyAccess` | `GacelaCrossModulePropertyAccess` | opt-in |
| A dependency the project's rules file forbids | `gacela.declaredModuleDependency` | `GacelaDeclaredModuleDependency` | opt-in |
| A pillar accessor declared with `#[ServiceMap]`, not `@method` | `gacela.serviceMapMissing` | `GacelaServiceMapMissing` | opt-in |
| A `#[ServiceMap]` accessor is called somewhere in its class | `gacela.serviceMapUnused` | `GacelaServiceMapUnused` | opt-in |

The first three opt-in rules need the namespace your modules live under, and the fourth also the rules file. Under PHPStan that is [one setting](module-boundaries.md#phpstan):

```neon
parameters:
    gacelaModules:
        rootNamespace: App
```

Both analysers also learn the types of the [pillar accessors](#typed-pillar-accessors) and of [`getProvidedDependency()`](#typed-provided-dependencies). Each finding says how to fix it:

```
Class App\Checkout\CheckoutFacade should extend Gacela\Framework\AbstractFacade
    💡 Rename it so it does not end in Facade. Extend Gacela\Framework\AbstractFacade only if it is its module's Facade.
```

**Which classes the first rule checks:**

- Every class named `*Facade`.
- A `*Factory`, `*Config`, `*Provider` or a kind you declared, when Gacela would resolve it: named `{Module}{Suffix}` or `{Suffix}`, in a namespace that has a Facade. An `ExpressionParserFactory` in `App\Compiler\Domain\Parser` is not checked.
- Not checked: interfaces, traits, enums, classes that already extend something else, and config extenders (a class with only `__invoke(GacelaConfig $config)`).

**What counts as a Facade:**

- The Factory rule and the written-name cross-module rule ask the class, not its name: a Facade is a class that extends `AbstractFacade`. A library's `PdfFacade` is not one, and neither is a class the analyser cannot load.
- The method-call rule keeps the name convention: a call on a `*Facade` or `*FacadeInterface` is allowed. See [what it accepts](module-boundaries.md#what-it-accepts).

Suppressing one rule:

```neon
# phpstan.neon
parameters:
    ignoreErrors:
        -
            identifier: gacela.suffixExtends
            path: src/Legacy/*
```

```xml
<!-- psalm.xml -->
<issueHandlers>
    <PluginIssue name="GacelaSuffixExtends">
        <errorLevel type="suppress">
            <directory name="src/Legacy"/>
        </errorLevel>
    </PluginIssue>
</issueHandlers>
```

### Holding a declared kind to its base

To check a [kind you declared](getting-a-dependency.md#resolve-a-kind-of-my-own), register the rule for its suffix:

```neon
# phpstan.neon
services:
    -
        class: Gacela\PHPStan\Rules\SuffixExtendsRule
        tags: [phpstan.rules.rule]
        arguments:
            suffix: Exporter
            expectedParent: App\Shared\AbstractExporter
```

## Typed pillars

A Facade, Factory or Provider names the pillar it reads in its docblock. `make:module` writes it for you:

```php
/**
 * @extends AbstractFactory<CheckoutConfig>
 */
final class CheckoutFactory extends AbstractFactory
{
    // $this->getConfig() is a CheckoutConfig
}
```

A Facade writes `@extends AbstractFacade<CheckoutFactory>`, and a Provider `@extends AbstractProvider<CheckoutConfig>`. Without it, the accessor has the type of the base class, such as `AbstractConfig`.

## Typed pillar accessors

Declare the pillar with `#[ServiceMap]` and the accessor has a type in both analysers. Write `className` as `X::class`: Psalm cannot read other constants there.

```php
#[ServiceMap(method: 'getFacade', className: CheckoutFacade::class)]
final class CheckoutController
{
    use ServiceResolverAwareTrait;

    public function __invoke(): Response
    {
        // Both analysers know this is a CheckoutFacade, and check the call on it.
        return $this->getFacade()->placeOrder();
    }
}
```

Both analysers report an accessor that neither this attribute nor a `@method` docblock declares as an undefined method. Psalm does not if you include `psalm-gacela.xml`.

A `@method CheckoutFacade getFacade()` docblock also gives the type. PhpStorm needs it, because it does not read the attribute. If you write both, keep them the same.

## IDE metadata

`ide:meta` tells PhpStorm what `getProvidedDependency()` returns:

```bash
vendor/bin/gacela ide:meta            # write .phpstorm.meta.php/gacela.meta.php
vendor/bin/gacela ide:meta --dry-run  # report what would change, write nothing
```

- An id that names a class or interface gives that type.
- A string id gives the return type of the `#[Provides]` method that registers it. Left out are ids that two Providers register with different types (`ide:meta` lists them), and methods that return `array`, a nullable or a union.

The file is generated. Add `.phpstorm.meta.php/` to `.gitignore`, and run the command again when a Provider changes; `doctor` reports an old file. If you have a single `.phpstorm.meta.php` file, move it into that directory first.

If your editor does not complete `getProvidedDependency(Provider::BILLING_FACADE)`, it may not read the value of the constant. The string-id types then apply only where you write the id itself.

## Typed provided dependencies

Ask for a dependency by its class name and it has a type, with no `@var`:

```php
// Both analysers know this is a Clock, and check the call on it.
$clock = $this->getProvidedDependency(Clock::class);
```

A constant of the module's own Provider has the return type of its `#[Provides]` method, docblock included:

```php
// CheckoutProvider: #[Provides(self::BILLING_FACADE)] public function billingFacade(): BillingFacade
$billing = $this->getProvidedDependency(CheckoutProvider::BILLING_FACADE); // BillingFacade
```

These stay `mixed`:

- an id written as a plain string, or registered only with `$container->set()`
- a constant of any class but the Provider that the Factory runs: `{Module}Provider` or `Provider` in its namespace
- a method that returns a closure or an object with `__invoke()`, because the container may call it

The type is what the Provider declares. The analysers do not see a value replaced by `extendService()`, by `$container->set()` with the same id, or by the Provider of a subclass of the Factory.

A Factory may also take its dependencies in its **constructor**:

```php
final class CheckoutFactory extends AbstractFactory
{
    public function __construct(
        private readonly Clock $clock,
    ) {
    }
}
```

## Facade interfaces

When `FooFacade` implements `FooFacadeInterface`, a public method of the Facade that is missing from the interface is reported. Code that holds the interface could not call it. A Facade without an interface of that name is not checked.

## Finding what 3.0 removes

3.0 stops reading a pillar accessor from a `@method` docblock or from the file's `use` statements. Use `#[ServiceMap]` instead. The runtime reports only the accessors that a run reaches; this rule finds all of them:

```neon
# phpstan.neon
services:
    -
        class: Gacela\PHPStan\Rules\ServiceMapMissingRule
        tags: [phpstan.rules.rule]
```

```xml
<!-- psalm.xml -->
<pluginClass class="Gacela\Psalm\Plugin">
    <serviceMapMissing/>
</pluginClass>
```

`vendor/bin/gacela migrate:service-map` writes the attributes for you. Each finding also names the one to add:

```
App\Wallet\WalletCommand::getFacade() is resolved from its @method docblock, which is deprecated and removed in 3.0
    💡 Declare it with #[ServiceMap(method: 'getFacade', className: WalletFacade::class)].
```

It checks classes that use `ServiceResolverAwareTrait` directly. You may keep the `@method` tag for your editor.

## Finding accessors nobody calls

A `#[ServiceMap]` attribute stays behind when the last call to its accessor goes. This rule finds it:

```neon
# phpstan.neon
services:
    -
        class: Gacela\PHPStan\Rules\ServiceMapUnusedRule
        tags: [phpstan.rules.rule]
```

```xml
<!-- psalm.xml -->
<pluginClass class="Gacela\Psalm\Plugin">
    <serviceMapUnused/>
</pluginClass>
```

It says nothing when a parent class or a trait mentions the accessor, or when the class could call it in a way the rule cannot read: a computed method name, a callable such as `[$this, $name]`, or an included template. It does not see a call from outside the class, such as `$command->getFacade()` in a test or a closure bound to the object, so search for the accessor before you remove it.

## Module boundaries

The cross-module rules, the cycle check, the rules file and the CI review have their own page: [Module boundaries](module-boundaries.md).

## One place the two analysers differ

A facade whose public method comes from a **trait** is judged by PHPStan and not by Psalm:

```php
final class CheckoutFacade extends AbstractFacade
{
    use LogicTrait;   // PHPStan reports logic in here, Psalm does not
}
```

Psalm does not show a plugin the methods a class gets from a trait. If your Facades use traits, check them with PHPStan.

## Why the rules ship with the framework

The rules describe the framework at one version, so they are released with it. Gacela also checks its own code with them on every build.

## Migrating from `gacela-project/phpstan-extension`

That package is abandoned, and everything it did is built in:

```bash
composer remove --dev gacela-project/phpstan-extension
```

| `phpstan-extension` | Built in |
|---|---|
| `includes: …/phpstan-extension/extension.neon` | `includes: …/gacela/phpstan-gacela.neon` |
| `parameters.gacela.modulesNamespace` | `parameters.gacelaModules.rootNamespace` |
| `parameters.gacela.excludedNamespaces` | `parameters.gacelaModules.sharedNamespaces` |

Its `EnforceModuleBoundariesForMethodCallRule` is `CrossModuleMethodCallRule` here. The built-in check also covers the classes a source names, so expect new findings. See [Module boundaries](module-boundaries.md).

## Troubleshooting

- **PHPStan can't find the file**: check that the include path resolves relative to your `phpstan.neon`.
- **Psalm reports `UnusedIssueHandlerSuppression` for `UndefinedMagicMethod`**: remove the include of `psalm-gacela.xml`, you no longer need it.

## See also

- [Module boundaries](module-boundaries.md): the cross-module rules, cycle check and rules file
- [PHPStan: ignoring errors](https://phpstan.org/user-guide/ignoring-errors)
- [Psalm configuration](https://psalm.dev/docs/running_psalm/configuration/)
- [Gacela ServiceMap](https://gacela-project.com/docs/service-map/)
