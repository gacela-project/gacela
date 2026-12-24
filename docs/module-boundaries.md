# Module Boundaries

One module may reach another only through its Facade. This page covers what checks that: two analyser rules, a cycle check, a rules file of your own, and a CI review of graph changes. To install the analysers, see [static analysis](static-analysis.md).

## The cross-module rules

They need the root namespace of your modules, so they are off until you set it. One half checks the names a source **writes**: `new`, static calls, constants, `extends`, `implements`, traits, attributes, `instanceof` and `catch`. Parameter, property and return types alone do not count. The other checks **method calls and properties** by the type of the object, which finds this:

```php
public function __construct(
    private readonly InvoiceRepository $invoices,  // App\Billing — another module
) {
}

public function createProcessor(): Processor
{
    return new Processor($this->invoices->findAll());  // names nothing here
}
```

### PHPStan

One setting enables both halves:

```neon
# phpstan.neon
parameters:
    gacelaModules:
        rootNamespace: App\Modules
```

The other keys are optional:

| Key | Default | What it does |
|---|---|---|
| `modulePathSegments` | `1` | How many segments under the root identify a module |
| `sharedNamespaces` | `[]` | Shared kernels, exempt from the check |
| `ignoreReceivers` | `[]` | Classes and interfaces whose methods and properties any module may use |
| `publicApiSegments` | `Shared`, `Transfer`, `Dto`, `Event` | Sub-namespaces that a module publishes ([see below](#the-namespace-convention)) |
| `rulesFile` | none | The [declared rules](#declaring-which-modules-may-depend-on-which) to check as well |

An unknown key stops the run, and so does another key without `rootNamespace`. PHPStan adds up the lists of included configs. To replace one, write `sharedNamespaces!:`.

The setting comes with `phpstan-gacela.neon`, which [phpstan/extension-installer](static-analysis.md#phpstan) loads for you. Before 2.11 each rule was a block of its own under `services:`. Those blocks still work. Replace them with the setting, because with both every finding comes twice. A block is still the way to check a second root namespace.

### Psalm

One `<crossModule>` element enables both halves:

```xml
<plugins>
    <pluginClass class="Gacela\Psalm\Plugin">
        <crossModule rootNamespace="App\Modules" modulePathSegments="1">
            <sharedNamespace>App\Modules\Shared</sharedNamespace>
            <ignoreReceiver>App\Modules\Shop\GlobalEnvironmentInterface</ignoreReceiver>
            <publicApiSegment>Shared</publicApiSegment>
            <publicApiSegment>Transfer</publicApiSegment>
        </crossModule>
    </pluginClass>
</plugins>
```

An unknown attribute or element is a configuration error, and so is a `<crossModule>` without `rootNamespace`. `modulePathSegments` must be a positive whole number.

### What it accepts

| Not reported | Notes |
|---|---|
| A **call** on a `*Facade` or `*FacadeInterface` | By name, whatever it extends |
| A **written name** of a class that extends `AbstractFacade` | A name that only ends in `Facade` is reported |
| Anything the other module [exports](#what-a-module-exports) | For your own classes, prefer this over `ignoreReceivers` |
| Anything in `sharedNamespaces`, in both directions | `App\Modules\Shared` does not cover `App\Modules\SharedFoo` |
| A **call** on a class in `ignoreReceivers`, or on what extends or implements it | For classes you cannot annotate, such as third-party ones. A written name is still reported |
| A **call** on a `Throwable`, such as `getMessage()` in a `catch` | `catch (ShopException)` itself writes a name, so it is reported |
| A receiver whose type the analyser does not know | |

A **property** follows the rules of a call: `$this->invoice->total` is reported, read or written, unless the module exports the class. So is `$status->value` on an enum: mark an enum that your module hands out with `#[PublicApi]`. Properties have their own identifier, `gacela.crossModulePropertyAccess`, so you can [suppress](static-analysis.md#what-is-checked) them and keep the calls.

A few writes are not seen: a property that a `foreach` writes to (`foreach ($rows as $invoice->total)`) and, in Psalm, a write by reference or in an unpacking with keys.

Code in a trait is checked in the module that owns the trait. It may also call into the module of the class that uses it. A trait without a module, or in a shared namespace, is checked as the class that uses it.

One line can give two findings: `(new ShopService())->run()` names the other module and calls into it.

To see how your modules depend on each other, run `vendor/bin/gacela debug:graph`.

## What a module exports

A Facade that returns an invoice has published the invoice too. A module says which classes others may use, besides its Facade, in two ways. Both analysers read both.

### `#[PublicApi]`

```php
use Gacela\Framework\Attribute\PublicApi;

#[PublicApi]
final class InvoiceRecord
{
    // ...
}
```

It works on classes, interfaces and enums. It is **not inherited**, so mark each exported type. Classes written by `dto:generate` have it.

### The namespace convention

Everything under a sub-namespace named `Shared`, `Transfer`, `Dto` or `Event` is exported, at any depth: `App\Billing\Shared\Invoice` and `App\Billing\Domain\Dto\Money`. Names match whole, so `App\Billing\EventHandler\` is not exported.

Change the list with `publicApiSegments` (PHPStan) or `<publicApiSegment>` (Psalm). To turn it off, write `publicApiSegments: []`, or one empty `<publicApiSegment/>`.

`sharedNamespaces` is something else: a full namespace that belongs to no module.

### Reading the surface back

```bash
vendor/bin/gacela debug:module Billing
```

The `Public API` section lists what the module exports, or `(none)`. In `--json` it is `publicApi`.

### What it does *not* do

An exported class may be used without the Facade. It does not allow a dependency that [the rules file](#declaring-which-modules-may-depend-on-which) forbids.

## Failing on dependency cycles

`debug:graph --check` exits non-zero when two modules depend on each other:

```bash
vendor/bin/gacela debug:graph --check
```

To allow a cycle on purpose, write it in a JSON file, with a reason:

```json
[
    {
        "modules": ["App\\Billing", "App\\Invoicing"],
        "reason": "reviewed 2026-07: bidirectional by design until the shared kernel lands"
    }
]
```

```bash
vendor/bin/gacela debug:graph --check --allowed-cycles=allowed-module-cycles.json
```

An entry that no longer matches a real cycle fails the check too, so the list stays current.

Without `--check` the command never fails on a cycle. `--allowed-cycles` and `--rules` are refused without it.

## Declaring which modules may depend on which

Write what your team agreed on in a JSON file:

```json
{
    "rules": [
        {
            "from": "App\\Payment",
            "deny": ["App\\Admin"],
            "reason": "reviewed 2026-08: billing must not reach back-office"
        },
        {
            "from": "App\\Reporting",
            "allow": ["App\\Shared"],
            "reason": "read-only module: the shared kernel and nothing else"
        }
    ]
}
```

- `deny` forbids the listed modules and allows all others.
- `allow` lists the **only** modules it may reach. An empty list means none.
- A rule has one of the two, and a `reason`.
- A rule for `App\Payment` also covers `App\Payment\Refunds`, but not `App\PaymentGateway`.

Check it in CI, for the whole graph:

```bash
vendor/bin/gacela debug:graph --check --rules=module-rules.json
```

and in the editor, with your analyser:

```neon
# phpstan.neon
parameters:
    gacelaModules:
        rootNamespace: App
        rulesFile: module-rules.json    # from the directory you run PHPStan in
```

```xml
<!-- psalm.xml -->
<pluginClass class="Gacela\Psalm\Plugin">
    <moduleRules rootNamespace="App" file="module-rules.json"/>
</pluginClass>
```

With PHPStan 2.1.2 and later, an edit of the rules file is noticed at once. With an older version, clear the result cache.

A `from`, `allow` or `deny` that matches no module fails the check, so a typo does not go unnoticed. **Only `debug:graph --check --rules` reports that**, not the analysers, so run it in CI:

```
✗ Module rule governs nothing: App\Paymnet matches no module. Remove the rule, or fix the namespace.
```

With a module name, `debug:graph Billing --check --rules=module-rules.json` reports only what involves that module, and no rules that match nothing.

`--check --format=json` writes the findings as a report:

```json
{
    "undeclaredCycles": [],
    "staleAllowedCycles": [],
    "forbiddenDependencies": [
        {"from": "App\\Payment", "to": "App\\Admin", "reason": "reviewed 2026-08: billing must not reach back-office"}
    ],
    "unknownRuleNamespaces": []
}
```

## Enforcing the same file from a test method

`Gacela\Console\Testing\ModuleAssertions` has the same checks as PHPUnit assertions:

```php
self::assertModuleDependsOnlyOn(InvoiceFacade::class, [BillingFacade::class, CustomerFacade::class]);
self::assertNoModuleCycles(__DIR__ . '/allowed-cycles.json');
self::assertModuleRulesHold(__DIR__ . '/module-rules.json');
```

A failure names the `use` statement, as `file:line`. See [Testing](testing.md#module-boundaries-in-a-test-method).

## Reviewing graph changes in CI

`--compare-to` shows a reviewer which module dependencies a pull request adds or removes:

```bash
# on the base branch
vendor/bin/gacela debug:graph --format=json > base-graph.json

# on the branch under review
vendor/bin/gacela debug:graph --compare-to=base-graph.json > graph-diff.md
```

The report is markdown with a mermaid diagram, ready for a GitHub comment. When the graph did not change, it writes **nothing** and exits with 0. An invalid baseline exits with 1.

`.github/workflows/module-graph.yml` in this repository is a working example.

## See also

- [Static analysis](static-analysis.md): setup, the pillar rules, typed accessors, suppression
- [CLI commands](cli.md): every `debug:graph` option
