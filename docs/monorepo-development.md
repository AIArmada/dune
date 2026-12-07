# Monorepo Development

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `composer ci` and applicable behavioral/no-dev verification gates.

In a Composer monorepo, install `aiarmada/dune` **once in the root `require-dev`**—never run separate `dune install` passes inside individual sub-packages. Dune discovers the root workspace, every `packages/*/composer.json`, and an optional nested Laravel host app together in a single architecture graph.

---

## Autoloading and source discovery

Keep PSR-4 declarations clean across root and packages:

- Every root PSR-4 namespace and every `packages/*/composer.json` production root must resolve unambiguously without overlapping paths (`namespace-path`, overlapping-root checks).
- Move shared or centralized test namespaces (`Tests\*`, `*\Tests\*`) out of `autoload` into `autoload-dev`.
- Keep any `autoload.files` or `autoload.classmap` entries inside scanned PSR-4 production directories, and never map symlinks or non-PHP files as classmaps.
- Map `Database\Factories\` -> `database/factories/` and `Database\Seeders\` -> `database/seeders/` in the root or nested application manifest; inside `packages/*/`, use package-prefixed `<PackageNamespace>\Database\Factories\` -> `database/factories/` and `<PackageNamespace>\Database\Seeders\` -> `database/seeders/` so PSR-4 namespaces stay unique across packages.

---

## Configuring a nested Laravel host application

If your monorepo contains a demo or workbench Laravel application (for example under `demo/`), declare it explicitly in the root `composer.json`:

```json
{
    "extra": {
        "dune": {
            "application": "demo",
            "ci": "external"
        }
    }
}
```

Requirements for `extra.dune.application`:

- The directory must contain its own `composer.json` with valid PSR-4 mappings **and** a real `artisan` entrypoint (not a `vendor/bin/testbench` symlink).
- You remain responsible for installing the nested host's dependencies, including its tests in your root `phpunit.xml` test suite, and starting its runtime services.
- Note that `extra.dune.ci: "external"` tells `dune install` and `dune sync` not to generate `.github/workflows/dune.yml`, allowing your monorepo's custom CI workflows to run Dune gates directly. (Remove any pre-existing `.github/workflows/dune.yml` before enabling `"external"`.)

---

## Cross-package boundaries and scaffolding

- **Scaffold paths:** always pass the actual PSR-4 source directory to `scaffold:*` commands (for example `vendor/bin/dune scaffold:package packages/billing/src --apply`).
- **Global resource uniqueness:** every `table:<name>` and `store:<name>` across all discovered packages and the host application may belong to **at most one feature** (`feature.json`). Extending an existing schema via another package's conditional migration does not grant write ownership.
- **Concrete driver isolation:** concrete classes in `Drivers\` and `Host\` cannot be imported directly across packages or inside features/Platform/Shared (`layer-direction`). Expose pure contracts in `Contracts/` or `Shared/Contracts/` and wire concrete bindings only inside canonical service providers (`*ServiceProvider.php` or `Providers/*ServiceProvider.php`).

Next: [Resource ownership](resource-ownership.md) · [Testing and CI](testing-and-ci.md)
