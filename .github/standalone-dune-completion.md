# Standalone Dune framework completion

## Objective

Make aiarmada/dune the single canonical source of the original Laravel Dune architectural framework. A fresh Laravel application or reusable package must adopt Dune without installing Commerce or Commerce Support. This is an upstream implementation ledger, not an assertion of completed work.

## Invariants

- Development-only tooling; generated runtime Platform components belong to the consumer and work with Composer --no-dev. No runtime imports from AIArmada\\Dune.
- No dependency on Commerce or Commerce Support, no product-specific policy, namespace exceptions, hardcoded consumer resource names, or application business logic.
- No backward compatibility, legacy aliases, obsolete parallel implementations, leftovers, backfills, broad suppressions or migration ratchets.
- Preserve strict fail-closed mechanical enforcement, PHP 8.5, Pest 5.3.7+, PHPStan 2.3 level 8, Pint, Rector and PostgreSQL 19 for Laravel CI.
- Preserve consumer-owned configuration, policies, tests and CI orchestration. Do not absorb unrelated consumer rules or scripts.
- Each implementation item requires passing and negative regression evidence; record exact commit and workflow run before marking done.

## Wave 0 — Baseline and parity matrix

- [ ] Map original app/package architecture, bootstrap, conversion, verification and correction responsibilities to executable rules, tooling and concise guidance.
- [ ] Compare all distinct downstream checker variants for genuine generic behavior gaps; do not import consumer-specific checks.
- [ ] Distinguish deliberately retired exception/ratchet mechanisms from accidental capability loss.
- [ ] Establish baseline CI and consumer fixture evidence.

## Wave 1 — Generic project discovery (P0)

- [ ] Explicitly distinguish Laravel app roots, Testbench package roots, and multi-package Composer monorepos; an artisan symlink to Testbench is not proof of an app.
- [ ] Support a separate nested host application with explicit, validated root/layout configuration and canonical paths; do not confuse package namespaces or app auxiliary files.
- [ ] Preserve fail-closed production/test autoload separation, symlink and overlapping-root validation, and duplicate resource detection.
- [ ] Add multi-package fixture with shared root tests and a separate host. Prove detection, discovery and source coverage; reject invalid layouts.

## Wave 2 — Configurable resource ownership (P0)

- [ ] Define a generic manifest/resource identity for configurable model tables and stores; prove the relationship between the declared logical resource and the actual supported model/query target.
- [ ] Align AST and PHPStan acceptance of package getTable() overrides. Reject unknown/custom/dynamic resolution unless provably mapped; no permissive fallback based merely on a resource category.
- [ ] Cover inherited and trait methods, Eloquent builders, relation/pivot targets, raw SQL, named cache stores and cross-package writes with positive and negative fixtures.
- [ ] Ensure ownership and cache metadata invalidation follow manifest/configuration changes.

## Wave 3 — Composable CI and distributed verification (P0)

- [ ] Support consumer-owned CI without generating an unwanted duplicate workflow; keep mandatory rule/doctor contracts intact.
- [ ] Provide independent architecture/analysis/format/refactor/test evidence entrypoints for external orchestration.
- [ ] Support distributed Pest inventory and JUnit identity/dataset reconciliation across shards: reject missing, duplicate, skipped, incomplete or unexpected test cases and failed shard results.
- [ ] Preserve consumer-defined PostgreSQL setup, credentials, worker isolation, automatic worker allocation, caching, custom gates and shard strategy. No hardcoded shard count.
- [ ] Prove default generated CI and externally orchestrated CI both enforce the required gates.

## Wave 4 — Canonical scaffolding and runtime templates

- [ ] Provide native Dune commands for application, focused package, modular package and feature scaffolding. Preview before apply; safe collision handling; no dummy business endpoints unless explicitly requested.
- [ ] Generate canonical FeatureCatalog, FeatureModule, ExtensionRegistry and application PlatformServiceProvider/cache/clear commands with correct namespace and lifecycle; packages must not mutate host globals.
- [ ] Prove deterministic discovery, one-time registration, extension resolution, cached/uncached parity, route/config cache integration and production --no-dev operation.
- [ ] Define a single canonical template ownership/synchronization strategy; no independently maintained framework copies, no runtime dependency on development tooling.

## Wave 5 — Verification and agent guidance

- [ ] Cover generic application/package development, conversion inventory and ownership mapping, route parity, verification and correction workflows through executable tools and concise Boost resources.
- [ ] Provide reusable verification harness contracts for launch, doctor, drive, evidence, cleanup and user-facing four-section Feature Maps without imposing a consumer's business journeys.
- [ ] Prove rule failures with negative tests; explain what requires behavioral evidence rather than static analysis.
- [ ] Verify Boost installs canonical Dune context directly from Dune in a fresh Laravel application with no Commerce packages.
- [ ] Avoid importing unrelated consumer rules, scripts or skill catalogs.

## Wave 6 — Independence and release gate

- [ ] Fresh Laravel 13 app installs Dune directly, scaffolds a feature, registers and boots it, proves PostgreSQL 19 commit/rollback, verifies routes and caches, resolves extensions and publishes Boost resources.
- [ ] Focused package and modular Testbench/Spatie fixtures pass all mandatory gates.
- [ ] Multi-package monorepo fixture passes discovery, cross-package ownership and distributed test verification.
- [ ] Production install without dev dependencies boots and executes generated runtime components.
- [ ] Verify dependency graph contains no Commerce or Commerce Support dependency.
- [ ] All project CI and consumer workflows green on the final exact SHA; document release/install procedure.

## Downstream cutover (separate PR, after upstream evidence)

The downstream Commerce audit is the motivating integration case, not a framework dependency. The audited Commerce main revision was dfa0c3f3b89ebfd170e1349077e597d4e9755a81 (75 package manifests, 154 feature manifests, 74 AST checkers, 74 ownership rules, 31 package-local module contracts, 62 production test namespace mappings, and 18 Pest shards). Revalidate counts and actual head before cutover.

- Install Dune directly as a root development dependency; migrate test namespace mappings into autoload-dev and integrate with existing CI.
- Compare all checker variants and demonstrate parity or intentional stronger enforcement before deleting copies.
- Remove generic Dune guidelines, five skill trees and redundant tooling from root and Commerce Support after replacement; preserve unrelated Commerce rules, domain policies, owner scoping, Boost orchestration and CI infrastructure.
- Keep generated consumer runtime implementations functional; Commerce Support is not the framework owner or distributor.
- Run complete downstream CI (all existing shards and PostgreSQL integration), verify publishing, and prove an unrelated Laravel consumer needs only Dune for Dune adoption.
- No production dependency from any consumer to Dune development tooling.

## Evidence ledger

| Wave | State | Evidence |
| --- | --- | --- |
| 0 | In progress | All fourteen checker variants inspected; see original-framework-parity.md. Baseline Dune, consumer and evaluation runs passed at 063329ea0a. |
| 1 | In progress | Testbench classification and explicit nested host discovery added; integration fixture and latest CI pending. |
| 2 | In progress | Finite allow-listed config-backed table targets and fail-closed AST/PHPStan enforcement implemented; integration tests and broader ownership parity pending. |
| 3 | In progress | External CI mode and distributed JUnit identity reconciliation implemented; workflow evidence, artifact provenance and fixture verification pending. |
| 4 | In progress | Preview/apply platform and feature scaffolding; provider wiring, runtime validation, synchronization and consumer proofs pending. |
| 5 | In progress | Added generic journey plan/run command and concise adoption, conversion and correction guidance; runtime fixture evidence pending. |
| 6 | Pending | |

Keep this ledger current as implementation proceeds. Remove or archive the temporary execution ledger at final closeout if durable documentation supersedes it.
