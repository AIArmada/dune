# Monorepo Development

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `vendor/bin/dune ci` and applicable behavioral/no-dev verification gates.

In a Composer monorepo, install `aiarmada/dune` **once in the root `require-dev`**—never run separate `dune install` passes inside individual sub-packages. Dune discovers the root workspace, every `packages/*/composer.json`, explicit members in `extra.dune.workspace.members`, including nested Laravel hosts. Namespaces must be unambiguous within each declared or observed dependency context. Independent applications may use the same namespace when their Composer contexts do not overlap. Level 8 and ownership analysis run separately for each observed autoload installation; missing source coverage blocks the tool.

---

## Autoloading and source discovery

Keep PSR-4 declarations clean across root and packages:

- Every production root must resolve unambiguously within its dependency context without overlapping paths (`namespace-path`, overlapping-root checks).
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
            "workspace": {"members": ["demo"]}
        }
    }
}
```

Requirements for `extra.dune.workspace.members`:

- Each host directory must contain its own `composer.json` with valid PSR-4 mappings **and** a real `artisan` entrypoint (not a `vendor/bin/testbench` symlink).
- `routes:snapshot [workspace-member]` and `cache:check [workspace-member]` select an exact member (use `.` for the root). Omit the member only when exactly one application exists; `dune ci` checks every discovered application.
- You remain responsible for installing the nested host's dependencies, including its tests in your root `phpunit.xml` test suite, and starting its runtime services.
- Dune does not write or remove CI workflows or Composer scripts. Your root workflow invokes the full `dune check` gate and reconciled tests; optional formatting/refactoring gates and runtime services remain consumer-owned.

---

## Dependency evidence

`inventory` and `feature:context` return manifest-declared local dependency candidates and observed installation evidence keyed by Composer member context. An installed package is associated with local source only when both its name and canonical install path match a discovered workspace member. A mirrored path repository or external installation does not establish that the workspace copy is loaded. Installed providers/replacements are candidates, not a reconstruction of Composer's solver; missing or unsupported installation metadata is unknown. Use actual host autoload and integration tests to establish runtime resolution.

## Cross-package boundaries and scaffolding

- **Scaffold paths:** always pass the actual PSR-4 source directory to `scaffold:*` commands (for example `vendor/bin/dune scaffold:feature packages/billing/src Billing --apply`).
- **Deployment-scoped resource uniqueness:** each declared `table:<name>` and `store:<name>` may belong to **at most one feature per deployment domain** (`feature.json`). Define `extra.dune.workspace.domains` when independently deployed members use the same logical resource names. Extending an existing schema via another package's conditional migration does not grant write ownership.
- Cross-package dependencies respect declared public feature surfaces; implementation directory names do not establish additional dependency restrictions.

Next: [Resource ownership](resource-ownership.md) · [Testing and CI](testing-and-ci.md)
