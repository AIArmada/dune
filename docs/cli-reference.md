# CLI Reference

Run commands from the repository root via `vendor/bin/dune`. Any nonzero exit code indicates a failure or unmet requirement.

---

## Command reference

| Command | Arguments | Purpose |
| --- | --- | --- |
| `install` | `[--dry-run]` | Writes Dune-managed development configuration and native agent resources; preserves Composer scripts and workflows. |
| `sync` | `[--dry-run]` | Updates managed development configuration and agent resources; preserves Composer scripts and workflows. |
| `doctor` | — | Verifies managed development configuration and native/Boost agent resources. |
| `diagnose` | `[--json] [--architecture-only] [--rule=<id>] [--feature=<name>]` | Emit structured AST, feature-map and PHPStan findings without changing enforcement or source. |
| `explain` | `<diagnostic-id> [--architecture-only]` | Recompute and select an exact current finding. |
| `architecture` | — | Runs AST, Composer autoload, manifest and test-suppression checks. |
| `analyse` | — | Runs native PHPStan Level 8 with the sole `missingType.generics` exception and Dune ownership rules in each observed Composer context. |
| `check` | — | Runs the full mandatory static gate (managed configuration drift precondition, then `architecture`, `analyse`, and `verify:map` when present). |
| `tests` | — | Runs Pest with strict flags (`--no-tia`, `--fail-on-skipped`, `--fail-on-incomplete`, `--fail-on-risky`, `--fail-on-empty-test-suite`) and JUnit identity reconciliation. |
| `ci` | — | Runs Dune check and reconciled tests, plus applicable Laravel cache parity. |
| `inventory` | Optional exact resource and deployment domain, e.g. `table:invoices storefront` | Prints source roots sorted by path, member directories, Composer package identities, declared local dependency candidates, observed Composer installation evidence, deployment domains, features, explicit exports, resource owners and focused-root metadata as deterministic JSON; with a resource, returns its owner, repository-qualified feature path, member directory, package identity, source path, and manifest. Specify a domain when ownership differs across deployments. Unknown or ambiguous resource exits 2. |
| `feature:context` | `<repository-relative-feature-path-or-file>` | Read-only feature context: exact member/package, domains, declared local dependency candidates, observed Composer installation evidence, manifest, resources, explicit exports, PHP files, public files and member test root (not inferred test ownership). Accepts the exact feature directory, its manifest or an existing PHP file inside it. Short, noncanonical or unknown paths fail. |
| `rules` | — | Prints active architectural and static rule IDs alongside remediation summaries. |
| `coverage` | — | Prints the machine-readable [rule coverage registry](../resources/rule-coverage.json). |
| `verify:map` | — | Validates H2 section structure, `Preconditions:`, code fences, HTML comments, and regular-file constraints under `verify/feature-map/*.md`. |
| `verify:run` | `<journey> [--dry-run]` | Executes a declared `verify/harness.json` journey (`launch` -> `doctor` -> `drive` -> `evidence` -> `cleanup`) and verifies non-empty artifacts survive cleanup. |
| `routes:snapshot` | `[workspace-member]` | Captures sorted application routes (`artisan route:list --json -vv` with `bin/route-snapshot.php` preloaded so `artisan` bootstrap state is preserved and `HttpKernel` resolves) to stdout for migration comparison. |
| `routes:compare` | `<before.json> <after.json>` | Compares two route snapshots and fails if route signatures diverge. |
| `cache:check` | `[workspace-member]` | Compares native Laravel cached and uncached route identity and expanded middleware using isolated route/config/service/package cache paths. Does not require non-empty middleware. |
| `tests:discover` | `<new-dir>` | Captures Pest discovery XML and path/dataset metadata into a fresh directory. |
| `tests:shard` | `<discovery-dir> <index/total> <new-dir>` | Executes shard `index` of `total` with strict flags and writes `junit.xml` + SHA-256 `receipt.json`. |
| `tests:reconcile` | `<discovery-dir> <shard-dir>...` | Verifies every shard `1..N`, SHA-256 bindings, exit status `0`, and exact 1:1 execution of all discovered tests. |
| `scaffold:focused` | `<source-root> <Name> [--apply]` | Previews or writes `<source-root>/<Name>ServiceProvider.php` for a focused non-modular package. Existing differing files and unsafe paths are rejected. |
| `scaffold:feature` | `<source-root> <PascalName> [--apply]` | Previews or creates `Features/<Name>/feature.json` and a native `FeatureServiceProvider.php`. Use the exact source root from `inventory`; preview by omitting `--apply`. |

Define Composer aliases in your own repository if desired; Dune does not install or validate consumer scripts.


## Structured diagnostics

A valid `diagnose` or `explain` invocation emits schema-versioned JSON; invalid arguments print usage to stderr. Its default scope is architecture, feature-map when applicable, managed configuration integrity (doctor) and PHPStan; `--architecture-only` deliberately omits doctor and PHPStan and cannot establish full static or CI acceptance. Exit 0 means the requested checks found no violations; exit 1 means violations exist even if a filter selects none; exit 2 means a check was blocked, arguments were invalid, or an explanation ID no longer exists. The report identifies completed checks, blockers, total and selected counts. Filters select output, not analysis inputs. Feature names match the exact feature FQCN or its short name across roots.

Each finding preserves its rule, source location, deterministic content-derived ID, classification, member, caller feature and manifest when known, remediation, and verification obligations. `architecture.writeOwner` is a confirmed foreign mutation; `architecture.writeOwner.unknown` is unresolved evidence. Ownership findings carry a closed `reason` (`confirmed_foreign_write`, `unsupported_operation`, `unresolved_connection`, `unconfirmed_target`, `unresolved_resource`, `unresolved_model_table`, `undeclared_resource`, `unresolved_caller`) that does not affect the finding ID. For a recognized model mutation, `model_candidate` identifies the inferred model class, including non-final models, builder and relation type parameters, and the using-class context of inherited calls. This is candidate type evidence, not a confirmed runtime receiver. The optional `table_config_keys` list records literal configuration references in model table accessor source, never runtime values. `pivot_candidate` records a declaring model, relation name, candidate literal pivot table (or null), and configuration references for recognized direct many-to-many definitions; it does not establish actual pivot ownership. The model candidate participates in the diagnostic ID so distinct model candidates on one source line are not conflated. `unresolved_model_table` means the model identity is known but its effective table is not; a custom or configured table accessor never supplies a guessed table. The report exposes separate `violations` and `unknowns` counts. Unknown-only analysis exits zero but reports `status: unknown`, not `clean`. Filters do not change the overall status. A blocked tool or invalid report is never a successful check. Native PHPStan type diagnostics retain their exact identifiers, locations and Composer contexts as violations. Identical findings are deduplicated across console and structured reports only after raw tool counts are validated. Global, internal or unidentifiable analysis failures are blockers. The managed Level 8 profile reads only additive local type evidence from native consumer PHPStan configuration, not enforcement overrides. Trait diagnostics identify the real source file and retain using-class analysis locations and context separately; ownership is associated with the actual execution feature, not the shared trait declaration. Resource context is catalog-enriched from structured PHPStan rule metadata; classification is determined from the producer identifier, not message text. No automatic edits are performed.
