# CLI Reference

Run commands from the repository root via `vendor/bin/dune`. Any nonzero exit code indicates a failure or unmet requirement.

---

## Command reference

| Command | Arguments | Purpose |
| --- | --- | --- |
| `install` | `[--dry-run]` | Writes managed `.dune/*` configs, native agent resources (`AGENTS.md`, `.agents/skills/dune-development/`, and optional `extra.dune.agents` targets), Composer `test`/`ci` gates and `dune:*` aliases, and generated GitHub CI (unless `extra.dune.ci` is `"external"`). |
| `sync` | `[--dry-run]` | Updates existing Dune-managed configuration files, agent resources (including reconciling Boost blocks and cleaning up deselected agent paths), scripts, and CI workflow after dependency or source-layout changes. |
| `doctor` | — | Verifies zero manual drift in `.dune/*`, native/Boost agent resources, generated CI workflow, and Dune-managed Composer scripts. |
| `architecture` | — | Runs AST, Composer autoload, route-group, manifest, comment-hygiene, and test-suppression checks. |
| `lint` | — | Checks code formatting with Pint (`--test`) and runs Rector (`--dry-run`). |
| `format` | — | Applies Pint code style formatting across project and quality paths. |
| `refactor` | — | Applies automated Rector upgrades configured in `.dune/rector.php`. |
| `analyse` | — | Runs PHPStan level 8 + Larastan with Dune's write-ownership, transaction, schema, and raw-SQL rules. |
| `check` | — | Runs the full mandatory static gate (`architecture`, `lint`, `analyse`, and `verify:map` when present). |
| `tests` | — | Runs Pest with strict flags (`--no-tia`, `--fail-on-skipped`, `--fail-on-incomplete`, `--fail-on-risky`, `--fail-on-empty-test-suite`) and JUnit identity reconciliation. |
| `ci` | — | Executes `composer test` (with root `COMPOSER` pinned and `COMPOSER_SKIP_SCRIPTS` cleared) plus `cache:check` when an application directory exists. |
| `ci:prepare` | — | Runs the optional project-defined `dune:prepare` Composer script before CI gates. |
| `inventory` | Optional exact resource, e.g. `table:invoices` | Prints source roots sorted by path, features, resource owners and writers with deterministic key/resource ordering as JSON; with a resource, returns its owning feature, source path, manifest path and sorted authorized writers. Unknown resource exits 2. |
| `rules` | — | Prints active architectural and static rule IDs alongside remediation summaries. |
| `coverage` | — | Prints the machine-readable [rule coverage registry](../resources/rule-coverage.json). |
| `verify:map` | — | Validates H2 section structure, `Preconditions:`, code fences, HTML comments, and regular-file constraints under `verify/feature-map/*.md`. |
| `verify:run` | `<journey> [--dry-run]` | Executes a declared `verify/harness.json` journey (`launch` -> `doctor` -> `drive` -> `evidence` -> `cleanup`) and verifies non-empty artifacts survive cleanup. |
| `routes:snapshot` | — | Captures sorted application routes (`artisan route:list --json -vv` with `bin/route-snapshot.php` preloaded so `artisan` bootstrap state is preserved and `HttpKernel` resolves) to stdout for migration comparison. |
| `routes:compare` | `<before.json> <after.json>` | Compares two route snapshots and fails if route signatures diverge. |
| `cache:check` | — | Runs isolated `platform:cache`, `config:cache`, and `route:cache` in a temporary `0700` directory via `APP_*_CACHE` env vars without modifying live `bootstrap/cache/*.php` files, resolves the HTTP kernel during route capture, rejects empty middleware on project-owned routes, and compares cached vs. uncached routes. |
| `tests:discover` | `<new-dir>` | Captures Pest discovery XML and path/dataset metadata into a fresh directory. |
| `tests:shard` | `<discovery-dir> <index/total> <new-dir>` | Executes shard `index` of `total` with strict flags and writes `junit.xml` + SHA-256 `receipt.json`. |
| `tests:reconcile` | `<discovery-dir> <shard-dir>...` | Verifies every shard `1..N`, SHA-256 bindings, exit status `0`, and exact 1:1 execution of all discovered tests. |
| `scaffold:app` | `[--apply]` | Previews or writes canonical application `app/Platform/` files and `platform:cache`/`clear` commands. |
| `scaffold:package` | `<source-root> [--apply]` | Previews or writes modular package `<source-root>/Platform/` files. |
| `scaffold:focused` | `<source-root> <Name> [--apply]` | Previews or writes `<source-root>/<Name>ServiceProvider.php` for a focused non-modular package. |
| `scaffold:feature` | `<source-root> <PascalName> [--apply]` | Previews or creates `Features/<Name>/feature.json` and `FeatureServiceProvider.php` / `FeatureModule.php`. |
| `scaffold:sync` | `<source-root> [--apply]` | Previews or upgrades existing canonical `Platform/` templates cleanly without touching manifests or feature modules. |

Composer script aliases (`composer dune:<command>`) are installed for `check`, `tests`, `ci`, `ci:prepare`, `architecture`, `analyse`, `lint`, `format`, `refactor`, `doctor`, `sync`, `inventory`, `rules`, `coverage`, `verify:map`, `cache:check`, `routes:snapshot`, and `routes:compare`. See [README Commands](../README.md#commands).

Application runtime scaffolding also installs `php artisan platform:cache` and `php artisan platform:clear` inside `app/Platform/Console/`.
