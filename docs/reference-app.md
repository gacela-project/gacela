# The reference application

An invoicing application inside this repository that uses every feature of Gacela
together. Read it to see how the parts fit. It runs on every pull request.

It lives in [`tests/Feature/ReferenceApp/`](../tests/Feature/ReferenceApp).
Repositories are arrays in memory: there is no HTTP and no database.

## The application

The application root is
[`tests/Feature/ReferenceApp/Invoicing/`](../tests/Feature/ReferenceApp/Invoicing),
with `gacela.php`, `config/` and the five modules.

| Module | What it is, and what it shows |
|---|---|
| `Customer` | The customer directory. A `#[Cacheable]` lookup with a per-reference key, and a shape declared with `declareDtoSchema()` whose generated class is committed. |
| `Billing` | Issues invoices. Reaches `Customer` through `#[Provides]` + `getProvidedDependency()`, and announces `Billing\Event\InvoiceIssuedEvent` through the injected event dispatcher without naming whoever reacts; runs a plugin stack of tax rules and a tagged set of validators; reads typed configuration against a declared schema. |
| `Payment` | Takes the money. Declares a fifth resolvable kind, `Gateway`; dispatches by key through a handler registry; gets a stricter retry policy than the rest of the application through a contextual binding. Its four pillars have other names (`PaymentApi`, `PaymentBuilder`, `PaymentSettings`, `PaymentDependencyProvider`), which `addSuffixTypeFacade()` and its three siblings make possible. |
| `Notification` | Delivers, and reacts. It handles Billing's `InvoiceIssuedEvent` with a plugin stack of channels, a header list the application extends with `extendService()`, and the resolver-event listener registered in `gacela.php`. |
| `Reporting` | Reads. Billing's declared shapes through `#[Provides]` and Customer's names through a `#[ServiceMap]` accessor, and nothing else. The boundary rules are about this module. |

`Shared/` is not a module: it has a clock that the host supplies, a retry policy,
the classes that extend the configuration, and the plugins that run at bootstrap.

### The two installed packages

[`Packages/`](../tests/Feature/ReferenceApp/Packages) has two Composer packages,
declared in a hand-written
[`installed.json`](../tests/Feature/ReferenceApp/Invoicing/vendor/composer/installed.json).

- `gacela-fixture/invoice-audit` is **kept**. It adds a delivery channel to the
  stack of `Notification` and a listener for `InvoiceIssuedEvent`. `gacela.php`
  does not name it.
- `gacela-fixture/legacy-numbering` is **refused**, with
  `dontDiscover(['gacela-fixture/legacy-numbering'])`. It would change the invoice
  numbers. See [the security note](packages.md#read-the-security-note-first).

### Configuration

- [`gacela.php`](../tests/Feature/ReferenceApp/Invoicing/gacela.php): read
  this one first.
- [`gacela-prod.php`](../tests/Feature/ReferenceApp/Invoicing/gacela-prod.php):
  only the differences, read when `APP_ENV=prod`.
- `config/app.php`, `config/app-prod.php`, `config/app-prod-eu.php`: the base
  layer and the two that refine it, the second with the `APP_REGION` dimension.
- [`services.php`](../tests/Feature/ReferenceApp/Invoicing/services.php):
  wiring as data, read by `loadDefinitions()`.
- [`module-rules.json`](../tests/Feature/ReferenceApp/Invoicing/module-rules.json):
  the boundaries, read by `debug:graph --check --rules` and by both analysers.

`payment.default_method` is set only in `config/app-prod.php`. Elsewhere the
default of the schema answers, because the base layer
[does not read the environment files](config-schema.md#which-files-the-keys-come-from).

## The harness

| | Asks |
|---|---|
| [`InvoicingFlowTest`](../tests/Feature/ReferenceApp/InvoicingFlowTest.php) | Does the application work? One flow (register, issue, pay, report), in development and as production in the EU region. |
| [`InvoicingToolingTest`](../tests/Feature/ReferenceApp/InvoicingToolingTest.php) | Do the commands work on it? It runs every command and checks the exit code and one fact of the output. |
| [`ReferenceAppUsesEveryFeatureTest`](../tests/Feature/ReferenceApp/ReferenceAppUsesEveryFeatureTest.php) | Does it use everything? It fails on any `GacelaConfig` method, attribute, trait or command that the application does not use and does not explain. |

```bash
composer test-feature -- --filter=ReferenceApp
```

Static analysis runs from the integration suite:

```bash
composer test-integration -- --filter=ReferenceAppTest
```

It checks the application at the strictest level, with the shipped rules and the
opt-in ones. Both configurations are worth copying:
[`phpstan-reference-app.neon`](../tests/Feature/ReferenceApp/phpstan-reference-app.neon)
and
[`psalm-reference-app.xml`](../tests/Feature/ReferenceApp/psalm-reference-app.xml).

## Sparring with a new feature

Try a new feature here before its API is final:

1. Find the module that has the problem the feature solves. If there is none, that
   is the first finding.
2. Use the feature there.
3. Run the three test classes and both analysers.
4. Write down every surprise.

## Two things it does not prove

- `module-rules.json` can say that nothing may depend on `Reporting`. It cannot say
  that Reporting may use only the *Facade* of Billing. The cross-module rules of the
  analysers check that.
- No graph shows that `Notification` reacts to `Billing`, because an event leaves no
  import behind. `debug:events` shows it.

## Regenerating the two shapes

`InvoiceRecord` and `CustomerProfile` are generated and committed. After a change of
their declaration or of the generator, run this from the repository root:

```bash
php tests/Feature/ReferenceApp/regenerate-shapes.php
```

`bin/gacela dto:generate` cannot do it here, because the application needs a `clock`
that only its host supplies. The script takes `--dry-run` and `--check` too.

Both files are excluded from the analysers.

## See also

- [Getting started](getting-started.md): the same ideas, one module at a time
- [CLI commands](cli.md): what each command does
- [Module boundaries](module-boundaries.md): the rules file and the cycle check
- [Static analysis](static-analysis.md): every rule
