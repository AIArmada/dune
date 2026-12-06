# Standalone Dune framework completion

## Objective

Make aiarmada/dune the single canonical source of the original Laravel Dune architectural framework. A fresh Laravel application or reusable package must adopt Dune without installing Commerce or Commerce Support. This ledger records the completed upstream implementation and its verified evidence. The Commerce cutover remains a separate downstream PR.

## Invariants

- Development-only tooling; generated runtime Platform components belong to the consumer and work with Composer --no-dev. No runtime imports from AIArmada\\Dune.
- No dependency on Commerce or Commerce Support, no product-specific policy, namespace exceptions, hardcoded consumer resource names, or application business logic.
- No backward compatibility, legacy aliases, obsolete parallel implementations, leftovers, backfills, broad suppressions or migration ratchets.
- Preserve strict fail-closed mechanical enforcement, PHP 8.5, Pest 5.3.7+, PHPStan 2.3 level 8, Pint, Rector and PostgreSQL 19 for Laravel CI.
- Preserve consumer-owned configuration, policies, tests and CI orchestration. Do not absorb unrelated consumer rules or scripts.
- Each implementation item requires passing and negative regression evidence; record exact commit and workflow run before marking done.

## Wave 0 — Baseline and parity matrix

- [x] Map original app/package architecture, bootstrap, conversion, verification and correction responsibilities to executable rules, tooling and concise guidance.
- [x] Compare all distinct downstream checker variants for genuine generic behavior gaps; do not import consumer-specific checks.
- [x] Distinguish deliberately retired exception/ratchet mechanisms from accidental capability loss.
- [x] Establish baseline CI and consumer fixture evidence.

## Wave 1 — Generic project discovery (P0)

- [x] Explicitly distinguish Laravel app roots, Testbench package roots, and multi-package Composer monorepos; an artisan symlink to Testbench is not proof of an app.
- [x] Support a separate nested host application with explicit, validated root/layout configuration and canonical paths; do not confuse package namespaces or app auxiliary files.
- [x] Preserve fail-closed production/test autoload separation, symlink and overlapping-root validation, and duplicate resource detection.
- [x] Add multi-package fixture with shared root tests and a separate host. Prove detection, discovery and source coverage; reject invalid layouts.

## Wave 2 — Configurable resource ownership (P0)

- [x] Define a generic manifest/resource identity for configurable model tables and stores; prove the relationship between the declared logical resource and the actual supported model/query target.
- [x] Align AST and PHPStan acceptance of package getTable() overrides. Reject unknown/custom/dynamic resolution unless provably mapped; no permissive fallback based merely on a resource category.
- [x] Cover inherited and trait methods, Eloquent builders, relation/pivot targets, raw SQL, named cache stores and cross-package writes with positive and negative fixtures.
- [x] Ensure ownership and cache metadata invalidation follow manifest/configuration changes.

## Wave 3 — Composable CI and distributed verification (P0)

- [x] Support consumer-owned CI without generating an unwanted duplicate workflow; keep mandatory rule/doctor contracts intact.
- [x] Provide independent architecture/analysis/format/refactor/test evidence entrypoints for external orchestration.
- [x] Support distributed Pest inventory and JUnit identity/dataset reconciliation across shards: reject missing, duplicate, skipped, incomplete or unexpected test cases and failed shard results.
- [x] Preserve consumer-defined PostgreSQL setup, credentials, worker isolation, automatic worker allocation, caching, custom gates and shard strategy. No hardcoded shard count.
- [x] Prove default generated CI and externally orchestrated CI both enforce the required gates.

## Wave 4 — Canonical scaffolding and runtime templates

- [x] Provide native Dune commands for application, focused package, modular package and feature scaffolding. Preview before apply; safe collision handling; no dummy business endpoints unless explicitly requested.
- [x] Generate canonical FeatureCatalog, FeatureModule, ExtensionRegistry and application PlatformServiceProvider/cache/clear commands with correct namespace and lifecycle; packages must not mutate host globals.
- [x] Prove deterministic discovery, one-time registration, extension resolution, cached/uncached parity, route/config cache integration and production --no-dev operation.
- [x] Define a single canonical template ownership/synchronization strategy; no independently maintained framework copies, no runtime dependency on development tooling.

## Wave 5 — Verification and agent guidance

- [x] Cover generic application/package development, conversion inventory and ownership mapping, route parity, verification and correction workflows through executable tools and concise Boost resources.
- [x] Provide reusable verification harness contracts for launch, doctor, drive, evidence, cleanup and user-facing four-section Feature Maps without imposing a consumer's business journeys.
- [x] Prove rule failures with negative tests; explain what requires behavioral evidence rather than static analysis.
- [x] Verify Boost installs canonical Dune context directly from Dune in a fresh Laravel application with no Commerce packages.
- [x] Avoid importing unrelated consumer rules, scripts or skill catalogs.

## Wave 6 — Independence and release gate

- [x] Fresh Laravel 13 app installs Dune directly, scaffolds a feature, registers and boots it, proves PostgreSQL 19 commit/rollback, verifies routes and caches, resolves extensions and publishes Boost resources.
- [x] Focused package and modular Testbench/Spatie fixtures pass all mandatory gates.
- [x] Multi-package monorepo fixture passes discovery, cross-package ownership and distributed test verification.
- [x] Production install without dev dependencies boots and executes generated runtime components.
- [x] Verify dependency graph contains no Commerce or Commerce Support dependency.
- [x] All project CI and consumer workflows green on the final exact SHA; document release/install procedure.

## Downstream cutover (separate PR, after upstream evidence)

The downstream Commerce audit is the motivating integration case, not a framework dependency. The audited Commerce main revision was dfa0c3f3b89ebfd170e1349077e597d4e9755a81 (75 package manifests, 154 feature manifests, 74 AST checkers, 74 ownership rules, 31 package-local module contracts, 62 production test namespace mappings, and 18 Pest shards). Revalidate counts and actual head before cutover.

- Install Dune directly as a root development dependency; migrate test namespace mappings into autoload-dev and integrate with existing CI.
- Compare all checker variants and demonstrate parity or intentional stronger enforcement before deleting copies.
- Remove generic Dune guidelines, five skill trees and redundant tooling from root and Commerce Support after replacement; preserve unrelated Commerce rules, domain policies, owner scoping, Boost orchestration and CI infrastructure.
- Keep generated consumer runtime implementations functional; Commerce Support is not the framework owner or distributor.
- Run complete downstream CI (all existing shards and PostgreSQL integration), verify publishing, and prove an unrelated Laravel consumer needs only Dune for Dune adoption.
- No production dependency from any consumer to Dune development tooling.

## Evidence ledger

Implementation revision: `34175bd546919192af7c55033b0f1a87fbf56b551a124b9d677112dadce70711`.

| Wave | State | Evidence |
| --- | --- | --- |
| 0 | Complete | [Original framework parity and fourteen checker variants](original-framework-parity.md); baseline and current consumer/core/evaluation workflows. Deliberate retirements are explicit. |
| 1 | Complete | Testbench classification, nested host paths, unsafe path rejection, shared tests and real nested host boot/cache checks. Core and consumer runs below. |
| 2 | Complete | Fail-closed finite config-backed physical table sets, positive/negative AST and PHPStan writer coverage, existing inherited/trait, query, pivot, raw SQL, store and cross-package controls. Manifest changes invalidate ownership cache; allowed config values are exhaustively declared rather than inferred from the active value. Core run below. |
| 3 | Complete | External CI mode, existing consumer hooks, independent gates, two real Pest shards with strict exits, identity reconciliation and missing/failed/altered receipt rejection. Core and consumer runs below. |
| 4 | Complete | App, focused package, modular package and feature scaffolding, explicit canonical template sync, collision and preview tests, generated runtime discovery, extension resolution and cache lifecycle. Core and consumer runs below. |
| 5 | Complete | Bounded Boost context, route parity, feature-map verification, project-owned verification journey, durable report and cleanup, real Laravel Boost publishing. Core, consumer and evaluation runs below. |
| 6 | Complete | Fresh Laravel 13 and Testbench 11/Spatie consumers with PostgreSQL 19, no-dev Laravel runtime boot, package independence and nested host, all three workflow types green on implementation revision. |

- [Dune: 101 tests, 758 assertions; mandatory static/format/refactor gates](https://github.com/AIArmada/dune/actions/runs/47682164799)
- [Laravel and Testbench monorepo consumer, including production no-dev, real PostgreSQL 19, distributed receipts and nested host](https://github.com/AIArmada/dune/actions/runs/47682164812)
- [Evaluation harness smoke](https://github.com/AIArmada/dune/actions/runs/47682164807)

The completion ledger is a documentation-only follow-up to the verified implementation revision. Check the PR head's own required workflows before merging.

## Explicit limits

- Dune governs generic mechanical architecture, not consumer business semantics. Authorization, tenancy, idempotency and arbitrary dynamic behavior still require consumer-owned verification.
- Configurable modular table ownership is intentionally finite and fail-closed. A consumer must declare all allowed physical targets and writers; arbitrary dynamic resolution is not supported.
- Distributed evidence hashes bind reports to discovery and detect corruption, not malicious artifact forgery. External CI must ensure trusted artifacts, matching source revision and equivalent checkout paths.
- Canonical Platform synchronization requires explicit review and apply; consumer-owned feature modules and provider registration are not overwritten.
- No Commerce-specific adoption, migration or deletion has occurred in this upstream PR. The downstream cutover must be proven on its own exact revision.


## Final hardening and real monorepo adoption trial

Verified implementation revision: `d17f4381f3b202f9661570ab08ec1a283e348f49e421eb749ae2c34a1ebc0259`.

- All five audit findings remediated, including failed-shard receipts, nested database mappings, command documentation, AST/PHPStan parity, relocatable cache.
- [Dune core CI](https://github.com/AIArmada/dune/actions/runs/47686420579): 108 tests and 789 assertions; PHPStan, Pint, Rector and Pest passed.
- [Laravel and Testbench consumer CI](https://github.com/AIArmada/dune/actions/runs/47686420822): canonical Platform dry-run leaves sources unchanged; apply followed by Pint/Rector/Pint produces byte-identical Platform files for both applications and packages; feature manifests, modules and provider registration remain unchanged. Real application boots and resolves routes/cache after Composer no-dev optimized authoritative classmap install.
- [Evaluation harness smoke](https://github.com/AIArmada/dune/actions/runs/47686420570): passed.

### Actual downstream source-level trial (not a cutover)

Commerce revision: `9d81c4696d922adf5cedccfedf473a03a3afa57f`. Dune implementation above was exercised in an isolated audit branch against an actual checkout. Commerce source was never pushed or changed in its repository. Diagnostic scripts are isolated from this PR; not part of the framework or release.

- [Initial trial](https://github.com/AIArmada/dune/actions/runs/47686430333): original layout correctly rejected 62 production test mappings. Relocation into autoload-dev and explicit demo/external CI configuration in the disposable checkout resolved source discovery. 75 production source roots identified (including demo). Installer preview succeeded; 31 modular package Platform previews succeeded. Per-root catalog validation counted 147 features before the Inventory catalog rejection.
- Inventory Stock declares abstract Eloquent base `AtomicInventoryLevelPersistence` as a writer of inventory_levels. This is not a concrete persistence writer. Refactor the actual mutation/transaction contract into concrete owning Actions/Persistence and prove atomicity, not merely delete the claim.
- Three features claim `table:webhook_calls`: Commerce Support Webhooks, CHIP WebhookDelivery, J&T Tracking. Establish one physical owner and owner-controlled APIs or prove distinct physical resources; do not simply discard claims.
- [Diagnostic second pass](https://github.com/AIArmada/dune/actions/runs/47686552146) used three manifest edits **only in the disposable checkout** to bypass the first catalog blockers and expose the remaining diagnostics, not as a remediation proposal. [Full report artifact](https://github.com/AIArmada/dune/actions/runs/47686552146/artifacts/16003027736) includes the original catalog report, diagnostic manifest edits, full diagnostic AST output and summaries. The trial is intentionally red on the original consumer; not a claim of successful Commerce integration.
- Diagnostic result: 9,882 emitted source findings (not unique defects): feature-private 4,909; comment-hygiene 3,182; action-shape 476; banned-footgun 546; layer-direction 155; model-table 310; api-leak 229; route-group 24; no-suppression 37; package-host 10; strict-types 4. Validate, group and remediate by root cause. In particular, Filament entrypoint adapters, cross-package API boundaries, drivers, and config-based model tables require deliberate downstream design rather than suppressions or global exemptions.
- The current diagnostics are consistent with deliberately stricter enforcement and do not establish a new generic Dune defect. Each finding still requires downstream triage, and any reproducible generic false positive should be corrected upstream with narrow positive and negative tests. No Commerce-specific exception or rule weakening introduced.
- Full Commerce Composer resolution, PHPStan ownership analysis, production runtime integration and 18-shard CI are not proven by this trial. No Commerce cutover or stable release claim until a dedicated downstream hard-cutover PR demonstrates those gates. Preserve unrelated Commerce policies and existing CI.
