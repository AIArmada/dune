# Package Development

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `composer ci` and applicable behavioral/no-dev verification gates.

Requiring Dune in a package's `require-dev` governs development and CI **without adding any runtime dependency** for downstream applications that install your package.

Always run `vendor/bin/dune install` at the package root. If you keep an Orchestra Testbench symlink `artisan -> vendor/bin/testbench`, Dune recognizes it automatically as a package entrypoint rather than a full Laravel application.

---

## Focused vs. modular packages

Choose the package structure that matches the scope of your library:

| Strategy | When to use it | Scaffold command |
| --- | --- | --- |
| **Focused package** | Small single-purpose package that doesn't need multi-feature catalogs or manifests | `vendor/bin/dune scaffold:focused src Quotes` |
| **Modular package** | Multi-feature Laravel package with isolated modules, resource manifests, and extension slots | `vendor/bin/dune scaffold:package src` + `scaffold:feature src Billing` |

---

## Focused packages

Preview first, then generate a clean service provider:

```sh
vendor/bin/dune scaffold:focused src Quotes
vendor/bin/dune scaffold:focused src Quotes --apply
```

Expose the generated provider in your package `composer.json` under `extra.laravel.providers` if Laravel package auto-discovery is desired. Focused packages may write provable local tables/stores (`DB::table('...')`, `Storage::disk('...')`, `Cache::store('...')`) from `Actions/`, `Persistence/`, or `Drivers/`, while unresolved dynamic targets and foreign resources still fail closed.

---

## Modular packages

Preview and scaffold the generic package `Platform/`, then add features:

```sh
vendor/bin/dune scaffold:package src
vendor/bin/dune scaffold:package src --apply
vendor/bin/dune scaffold:feature src Billing --apply
```

In your package's main service provider (e.g., `src/Providers/BillingServiceProvider.php` or `src/BillingPackageServiceProvider.php`), wire discovery cleanly across `register()` and `boot()`:

1. **Discover features** with `FeatureCatalog::load($packageRoot, 'Acme\\Billing', 'src')`, passing the package's root PSR-4 namespace (`'Acme\\Billing'`, or `__NAMESPACE__` only when the provider itself sits at that root namespace) and source directory (`'src'` default, or e.g. `'lib'`).
2. **Bind `ExtensionRegistry`** using `$catalog['extensions']`.
3. **Validate each module contract** before instantiating it (`Features\<Name>\FeatureModule` must implement `<PackageNamespace>\Platform\FeatureModule`).
4. **Delegate `register($this->app)` and `boot($this->app)`** in their respective Laravel lifecycle methods.

See the executable reference implementation in [the Testbench consumer fixture](../tests/package-consumer.sh).

---

## Package-specific rules

- **Never import `App\*`.** Publish pure contracts, events, or config keys so packages remain independent of any specific host app (`package-host`).
- **Never mutate host-global settings.** Do not call `Model::unguard()`, `Model::shouldBeStrict()`, `Model::preventLazyLoading()`, `Date::use()`, or `DB::prohibitDestructiveCommands()` from package runtime or auxiliary files.
- **Make public APIs explicit.** Publish intentional entry surfaces under `Api/`, `Contracts/`, and `Data/`, or declare exact feature-relative PHP class files in `feature.json` `exports`; native Laravel types and mutable contracts are permitted. Do not import another feature's private implementation.
- **Keep tests in `autoload-dev`.** Place test suites under `tests/` and package factories/seeders under standard `database/factories/` and `database/seeders/`.
- **Test against a real Laravel host.** Use Orchestra Testbench (verified with Testbench 11) so booting, service registration, routes, and database migrations are exercised realistically.

Next: [Resource ownership](resource-ownership.md) · [Monorepo development](monorepo-development.md) · [Testing and CI](testing-and-ci.md)
