# CLI Reference

Run commands from the repository root via `vendor/bin/dune`. Any nonzero exit code indicates a failure or unmet requirement.

---

## Command reference

| Command | Arguments | Purpose |
| --- | --- | --- |
| `install` | `[--dry-run]` | Writes managed `.dune/*` configs, native agent resources (`AGENTS.md`, `.agents/skills/dune-development/`, and optional `extra.dune.agents` targets), Composer `test`/`ci` gates and `dune:*` aliases, and generated GitHub CI (unless `extra.dune.ci` is `"external"`). |
| `sync` | `[--dry-run]` | Updates existing Dune-managed configuration files, agent resources (including reconciling Boost blocks and cleaning up deselected agent paths), scripts, and CI workflow after dependency or source-layout changes. |
| `doctor` | — | Verifies zero manual drift in `.dune/*`, native/Boost agent resources, generated CI workflow, and Dune-managed Composer scripts. |
| `diagnose` | `[--json] [--architecture-only] [--rule=<id>] [--feature=<name>]` | Emit structured AST, feature-map and PHPStan findings without changing enforcement or source. |
| `explain` | `<diagnostic-id> [--architecture-only]` | Recompute and select an exact current finding. |
| `architecture` | — | Runs AST, Composer autoload, manifest and test-suppression checks. |
| `lint` | — | Checks code formatting with Pint (`--test`) and runs Rector (`--dry-run`). |
| `format` | — | Applies Pint code style formatting across project and quality paths. |
| `refactor` | — | Applies automated Rector upgrades configured in `.dune/rector.php`. |
| `analyse` | — | Runs PHPStan level 8 + Larastan with Dune's write-ownership, schema, and raw-SQL rules. |
| `check` | — | Runs the full mandatory static gate (`architecture`, `lint`, `analyse`, and `verify:map` when present). |
| `tests` | — | Runs Pest with strict flags (`--no-tia`, `--fail-on-skipped`, `--fail-on-incomplete`, `--fail-on-risky`, `--fail-on-empty-test-suite`) and JUnit identity reconciliation. |
| `ci` | — | Executes `composer test` (with root `COMPOSER` pinned and `COMPOSER_SKIP_SCRIPTS` cleared) plus `cache:check` when an application directory exists. |
| `ci:prepare` | — | Runs the optional project-defined `dune:prepare` Composer script before CI gates. |
| `inventory` | Optional exact resource and deployment domain, e.g. `table:invoices storefront` | Prints source roots sorted by path, member directories, Composer package identities, declared local dependency candidates, deployment domains, features, explicit exports, resource owners and writers as deterministic JSON; with a resource, returns its owner, repository-qualified feature path, member directory, package identity, source path, manifest and sorted writers. Specify a domain when ownership differs across deployments. Unknown or ambiguous resource exits 2. |
| `feature:context` | `<repository-relative-feature-path-or-file>` | Read-only feature context: exact member/package, domains, declared local dependency candidates, manifest, resources, explicit exports, PHP files, public files and member test root (not inferred test ownership). Accepts the exact feature directory, its manifest or an existing PHP file inside it. Short, noncanonical or unknown paths fail. |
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

## Structured diagnostics

A valid `diagnose` or `explain` invocation emits schema-versioned JSON; invalid arguments print usage to stderr. Its default scope is architecture, feature-map when applicable, managed configuration integrity (doctor) and PHPStan; `--architecture-only` deliberately omits doctor and PHPStan and cannot establish full static or CI acceptance. Exit 0 means the requested checks found no violations; exit 1 means findings exist even if a filter selects none; exit 2 means a check was blocked, arguments were invalid, or an explanation ID no longer exists. The report identifies completed checks, blockers, total and selected counts. Filters select output, not analysis inputs. Feature names match the exact feature FQCN or its short name across roots.

Each finding preserves the original message and rule, source location, deterministic content-derived ID, caller feature and manifest when known, canonical remediation, illustrative examples, risk, forbidden changes and verification obligations. IDs are stable for identical findings, not across arbitrary source edits. Resource context is resolved from the canonical catalog using resource descriptions emitted by the ownership rule; unresolved targets remain unresolved and no owner is inferred. The resource relationship distinguishes same-feature, foreign-feature and outside-feature callers; foreign-feature and outside-feature writes require delegation through the owning public API at an allowed boundary; core layers must not directly import a feature. Unresolved resources take precedence over delegation. Structural risk is not a proof that a change is safe; all findings require review and no automatic edit is performed. Generic PHPStan errors retain their identifiers and messages with conservative guidance rather than invented Dune semantics. Catalog or tool errors block the affected checks; managed drift blocks reliance on PHPStan, and absent optional feature maps follow the existing static gate; an invalid or incomplete PHPStan report cannot appear clean. Nonzero process failures retain exit status and bounded stderr (or process failure detail if stderr is empty); normal analysis findings remain violations, not tool failures. The examples are patterns, not generated patches. Run the existing full gate for acceptance.
