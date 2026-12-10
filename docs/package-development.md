# Package Development

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `vendor/bin/dune ci` and applicable behavioral/no-dev verification gates.

Requiring Dune in a package's `require-dev` governs development and CI **without adding any runtime dependency** for downstream applications that install your package.

Always run `vendor/bin/dune install` at the package root. If you keep an Orchestra Testbench symlink `artisan -> vendor/bin/testbench`, Dune recognizes it automatically as a package entrypoint rather than a full Laravel application.

---

## Focused vs. modular packages

Choose the package structure that matches the scope of your library:

| Strategy | When to use it | Scaffold command |
| --- | --- | --- |
| **Focused package** | Small single-purpose package that doesn't need multi-feature catalogs or manifests | `vendor/bin/dune scaffold:focused src Quotes` |
| **Modular package** | Multi-feature Laravel package with explicit feature ownership and public exports | `vendor/bin/dune scaffold:feature src Billing` |

---

## Focused packages

Preview first, then generate a clean service provider:

```sh
vendor/bin/dune scaffold:focused src Quotes
vendor/bin/dune scaffold:focused src Quotes --apply
```

Expose the generated provider in your package `composer.json` under `extra.laravel.providers` if Laravel package auto-discovery is desired. A focused package may declare its logical resources in a source-root `feature.json`. Native implementation locations are consumer-owned; confirmed foreign mutations block, while unresolved targets or caller association remain visible as unknown.

---

## Modular packages

Optionally scaffold a feature:

```sh
vendor/bin/dune scaffold:feature src Billing
vendor/bin/dune scaffold:feature src Billing --apply
```

Register the native feature provider from your package's existing Laravel service provider using `$this->app->register(FeatureServiceProvider::class)`. Alternatively use the provider directly in Composer package discovery. Use native bindings, tags, events and configuration for composition. The development manifest and Dune are not needed at runtime.

See the executable reference implementation in [the Testbench consumer fixture](../tests/package-consumer.sh).

---

## Package-specific rules

- **Never depend on an actual host application.** Publish contracts, events or config keys so packages remain independent of the host (`package-host`). The rule uses discovered application coordinates, not a reserved namespace spelling.
- Host-wide configuration belongs to the consumer application's own composition. Verify intentional package integration and its effect on the host with tests.
- **Make public APIs explicit.** Publish intentional entry surfaces under `Api/`, `Contracts/`, and `Data/`, or declare exact feature-relative PHP class files in `feature.json` `exports`; native Laravel types and mutable contracts are permitted. Do not import another feature's private implementation.
- **Keep tests in `autoload-dev`.** Place test suites under `tests/` and package factories/seeders under standard `database/factories/` and `database/seeders/`.
- **Test against a real Laravel host.** Use Orchestra Testbench (verified with Testbench 11) so booting, service registration, routes, and database migrations are exercised realistically.

Next: [Resource ownership](resource-ownership.md) · [Monorepo development](monorepo-development.md) · [Testing and CI](testing-and-ci.md)
