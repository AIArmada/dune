# Dune: Laravel-native modular governance — rectification contract

Status: accepted implementation scope for this draft PR; not a statement that the existing engine already conforms.

## Mission and decision hierarchy

Dune is a development-only agent navigation and modular architecture tool for ordinary Laravel repositories, standalone Composer packages and Composer monorepos. Laravel remains the implementation authority. Prefer idiomatic Laravel over inventing a Dune-specific ORM, container, event system, migration mechanism or runtime framework. Domain behavior, authorization, tenant isolation, concurrency, connection identity and transactional integrity are non-negotiable. Reduce cognitive load through locality, predictable ownership, clear public surfaces and deterministic discovery.

A structural violation is a proven contradiction of the declared architecture. Uncertainty is not a violation and is not proof of safety. Do not equate inability to statically prove a Laravel operation with incorrectness. Surface uncertainty separately with precise evidence and next verification steps. Never auto-repair by changing behavior, rewriting a test to accept lost functionality, disguising a call, or adding a wrapper merely to appease analysis. No compatibility modes, duplicate engines, legacy aliases, leftovers, backfills, baselines or suppressions.

## Target operating model

| Concern | Target |
| --- | --- |
| Feature identity and directory locality | Enforce consistent feature paths and Composer PSR-4 namespaces; keep related code together. |
| Public versus private cross-feature dependencies | Enforce declared public entry surfaces and detectable private dependencies; public surface may deliberately expose native Laravel types or models when appropriate. No mandatory DTO conversion. |
| Ownership | One responsible feature/package per declared logical resource in its workspace scope; identify resource owners in inventory. Reject duplicate claims and confirmed unauthorized foreign mutations. Do not demand enumerating every internal method/class as writer merely to prove syntax. Native table names, prefixes and connection selection remain Laravel concerns. |
| Unresolved dynamic dependencies or writes | Report evidence as unknown, not an automatic violation or a verified pass. Require appropriate behavioral verification; do not promise universal proof. |
| Laravel implementation | Native Eloquent models (including non-final, traits, inheritance, pivots, casts, touches, relationships, observers), native transactions on actual connections, DI/container, events, queues, routes, configuration, caches, filesystem, HTTP and migrations are valid. No universal action readonly/finality, model literal table/finality, API immutability, hand-written SQL requirements or service-location ban. |
| Quality and verification | Preserve consumer test inventory and execution integrity. Quality tools are independent from architecture proof; consumer owns PHPStan level, Pint/Rector profiles, PHP/Laravel dependency versions and CI orchestration. Dune must not mutate or silently replace those choices. |
| Runtime | Dune has no production dependency or runtime requirement; use normal Laravel service providers and package discovery. No mandatory generated platform/cache/catalog/extension runtime when native mechanisms suffice. |
| Agent workflow | Discover source root, feature, owner, declared entry surfaces, context, tests and adjacent dependencies with concise deterministic tools. Worktree-safe, read-only queries first. Scaffolding optional, native, minimal and non-destructive. Use focused startup guidance with linked detail and require independent source comment review. |

## Repository topologies

1. Normal Laravel repo: root composer.json, app PSR-4, optional features under app/Features; native bootstrap/providers, routes, migrations, config and tests remain valid. A single-feature app may remain a focused root; no forced modularization of unrelated infrastructure.
2. Standalone Laravel package: root composer.json with src or custom PSR-4 mapping, native package provider, focused package or modular package. Composer package root is a first-class ownership identity; no App dependency or Dune runtime import. Testbench is optional.
3. Monorepo: one root Dune dev install; discover actual Composer source roots of root, packages, and explicitly declared workspace members/hosts (including nested paths, multiple hosts where configured). A package is not a feature and must not be flattened into host namespace. Root-qualified feature identity prevents ambiguous short names. No dependency on Commerce naming conventions. Use one canonical resolver for every topology, safe canonical paths, deterministic ordering, no symlink escape, overlapping/ambiguous namespace detection. Do not infer ownership across independent deployment domains simply because logical names match; require explicit workspace scope/identity where needed. Same logical table name in independent apps is allowed; duplicate claims within a shared ownership scope are not. Do not infer physical DB identity from a name.
4. Nonstandard but valid Composer paths, empty source roots and focused packages: detect explicitly, present actionable discovery errors, no hidden exclusions.


## Workspace and ownership data model

Implement the following as a single canonical schema and resolver, not separate app/package/monorepo engines.

### Discovery

- A workspace is the directory of the Composer manifest from which Dune is invoked. Root-only dev installation in a monorepo. Composer package identity and the normalized manifest-relative directory are the repository coordinates; never identify a feature solely by its short name or PHP namespace.
- The root Composer package is always a member. Discover local `packages/*/composer.json` members deterministically. Allow additional exact relative member directories through `extra.dune.workspace.members`; no recursive repository crawl, globs supplied by the consumer, symlink escape, vendor scanning, traversal, or guessed nested applications. Validate every explicit member; report missing or malformed manifests. Deduplicate the same canonical member rather than scan twice.
- Infer application vs package from that member's actual Laravel entrypoint and Composer metadata, not whether a class namespace happens to be `App`. A Testbench entrypoint does not turn a library into a deployed application. Do not assume one host per monorepo; root applications may coexist with packages and other hosts.
- Build each member's namespace map from its production Composer autoload declarations. Identify duplicate/overlapping source ownership or ambiguous namespace resolution within the same dependency context. Two independent Laravel apps can legitimately both use `App\\`; each is resolved in its own member graph. Do not use longest-prefix matching across unrelated deployment contexts. Use declared local Composer dependencies (and host package composition) to determine visibility, including explicit local replacement/provided package identities where actually resolvable; unresolved external dependencies are outside local feature proof.
- Dependency navigation distinguishes declared local candidates from observed Composer 2 installation metadata. Read each member's installed.json without executing vendor code; match the installed package name and canonical install path to a workspace member. External or mirrored installations are not proof that local source is loaded. A package installed from a local path may have evidence in the host's context as well as its own. Provider/replacement candidates remain explicit; neither metadata nor a declaration proves a fresh solver run, a matching version constraint, or PHPStan autoload isolation. Missing installations are unknown, not absent dependencies.
- Tests, config, migrations, routes, bootstrap, factories and seeders are discovered from each member and mapped to their actual owner/context; they are not forced into artificial PSR-4 or feature directories. Report unknown association instead of inventing it. Honor native Composer/Laravel layout and package discovery. Workspace root quality execution remains consumer-owned.

### Feature metadata

Use one minimal feature metadata format. Proposed canonical manifest:

```json
{
  "schema": 1,
  "name": "Billing",
  "owns": ["table:invoices", "table:invoice_lines"],
  "exports": ["Models/Invoice.php", "Events/InvoiceIssued.php"]
}
```

The feature folder's `Api/` surface is public by convention; optional exact feature-relative exported class files permit native Eloquent models, events, traits and other intentional public classes without forcing duplication or relocation. Validate regular files, path containment, class/path identity, exact case, duplicate entries and existence. No wildcard exports, no private class wrappers solely for checker approval. Other feature classes are private. The list of resources names responsibility, not a registry of every possible internal writer method. Feature metadata is dev-time; native providers register runtime behavior. Focused packages or non-modular root responsibilities may use the same manifest at their source root; use a single owner resolver. Do not require empty manifests in unrelated infrastructure directories. Reject nested/overlapping feature ownership and contradictory declarations. Schema replacement is a hard cut: remove obsolete writer lists, runtime extension registry fields and parser branches only after the new schema, scaffolds, commands, fixtures and docs are consistent.

### Deployment resource scope

Default: a single resource scope for a normal repository or a shared-deployment monorepo. For independent deployments declare exact membership in `extra.dune.workspace.domains`, for example:

```json
{
  "extra": {
    "dune": {
      "workspace": {
        "members": ["apps/storefront", "apps/backoffice"],
        "domains": {
          "storefront": ["apps/storefront", "packages/billing"],
          "backoffice": ["apps/backoffice", "packages/audit"]
        }
      }
    }
  }
}
```

Validate named domains and member references. Each deployed host and relevant local package must belong to the declared applicable domain; reusable packages may be included in multiple domains. Distinct owners of the same logical resource within one domain are an error; the same resource declaration by the same reusable package across domains is not a duplicate. Independent domains may use the same logical table names. Resource identity is (domain, kind, logical name), never presumed physical table identity. Connection prefixes, schema/search path, aliases, tenant database routing and custom runtime table resolution require integration evidence; Dune must not rewrite them to manufacture a static proof. If a resource is not declared, inventory says undeclared, not invented owner. Shared caches/disks are not automatically exclusive just because the Laravel store name matches; claims must describe intentional resource scope, not imply all writes to a generic default cache belong to one feature.

### Enforcement examples

| Situation | Expected disposition |
| --- | --- |
| Duplicate resource owners in one deployment domain | Confirmed structural violation |
| A feature imports a different feature's private class, including a resolved alias or type reference | Confirmed structural violation |
| A feature imports the other feature's exported Eloquent model or API | Valid dependency; no automatic permission to mutate foreign resources |
| An authorized owner calls native Eloquent save, sync, attach, detach, observer, cast or transaction | Valid when no contradictory boundary is proven; no syntax-based rejection |
| A foreign feature directly calls a known model or literal table mutation with a resolved foreign owner | Confirmed ownership violation |
| A native dynamic table, relationship, callback or runtime connection target cannot be resolved | Unknown evidence; distinguish from a proven violation and from a verified pass |
| An explicitly named same resource in independent deployment domains | Valid; no global logical-name collision |
| A package directly imports its host's App class | Confirmed boundary violation in the relevant dependency context |
| Root composition registers native feature service providers and routes | Valid; no mandatory generated runtime platform |
| Standard Laravel model inheritance, non-final class, ordinary container calls, named routes, mutable DTOs | Valid Laravel implementation choices |

### Diagnostic and completion contract

Every diagnosis must carry a stable rule ID, member identity, optional feature and resource scope, evidence (file/line and resolved target), classification (`violation`, `unknown`, `tool_blocked`), and next verification step. A violation is a demonstrated architectural contradiction. Unknown is neither a violation nor an assertion of safety; it is not hidden by a clean structural summary. A blocked tool run never passes. Structural gate exits nonzero on confirmed violations or tool failures. Unknown inventory remains visible with separate counts and evidence, and release/acceptance requires relevant behavioral proof under consumer CI; never claim Dune statically verifies all writes. Do not use a message-text regex to infer confirmed ownership: producers must communicate structured proof status or distinct identifiers with documented meaning.

Keep the public command surface small: deterministic workspace/feature inventory, owner lookup, locate/context, dependency/boundary checks, diagnostics/explain, optional native scaffolding and verification utilities. Existing commands must either be replaced canonically or deliberately retained with native behavior; no obsolete parallel engine, duplicate configuration, silent fallback, or unsupported claim of backwards compatibility. Generated resources must remain aligned with the active rule set and exact installed version.


## Canonical enforcement matrix (target, not yet implemented)

Keep blocking: development-only boundary, source path/namespace integrity, valid feature metadata and duplicate resource ownership, proven cross-feature private dependency and confirmed foreign durable write, no analysis suppression or misleading verification, safe filesystem/scaffold path handling. Keep package-to-host dependency isolation at the architecture boundary. Keep test discovery/reconciliation integrity.

Remove implementation-level mandates from the Dune architecture gate: strict-types, action-shape, api-shape, framework-type api-leak, literal/final model-table, transactionOwner, rawSql as blanket template policy, route-group shape, generic banned-footgun rules, and layer-direction constraints based solely on directory names or Laravel SDK types rather than dependency boundaries. These are not Dune-specific governance; PHPStan/Laravel/security tests or project-owned standards may independently reject actual bugs. Retain proven architecture violations and native quality verification rather than renaming retired rules into compulsory advisories. Review package-host global mutation subrule separately from forbidden host dependency. Preserve anti-bypass proof for retained cross-owner rules; do not wholesale convert an actual foreign write into an unknown. Do not maintain an inactive parallel old engine.

Source comment hygiene is a required [independent review step](../resources/boost/skills/dune-development/references/rules-and-remediation.md#source-comment-review) in the published agent workflow. Reviewers must justify each exception from evidence in the diff and affected code. The architecture gate continues to detect known suppression directives.

## Implementation and verification ledger

- [x] W0: establish separate scope, baseline and acceptance contract; document concrete Commerce counterexamples and policy disposition.
- W1 incremental: hard-cut list-based resource ownership and focused source-root metadata; remove writer and extension registrations, update catalog inventory and consumer fixtures. Dependency-scoped namespace resolution remains outstanding.
- [ ] W1: canonical topology discovery, package/root identity, feature metadata and public entry surfaces. Specify strict schema, deterministic owner identities, focused-root rules, collision scope, dependency graph and workspace declaration. Replace affected Catalog/Project/CatalogSet code and tests as a coherent cutover.
- W1 implementation in progress: canonical `Project` discovery now includes exact `extra.dune.workspace.members` alongside root and conventional packages, deduplicates paths, validates the JSON shape and rejects traversal, globs, missing manifests and symlinked members (`54fc1197`, `e58a0b40`). `Catalog` validates explicit native class exports and `Architecture` honors them for cross-feature/package references without granting durable write authority (`807e1547`, `0c1519e1`, `325596c6`). Fixtures cover native models, traits, package events, private imports and invalid paths. All three workflows passed at `325596c6`: [Dune](https://github.com/AIArmada/dune/actions/runs/48549344634), [Laravel consumer](https://github.com/AIArmada/dune/actions/runs/48549344692), [evaluation](https://github.com/AIArmada/dune/actions/runs/48549344937). Guidance and managed resources aligned through `e31a03f0`; exact-head verification still required. This is not a completed W1. Deployment-domain catalog implementation: root-qualified member coordinates (`.` for the root), explicit domain validation, per-domain resource claims, scoped ownership diagnostics, CLI domain lookup, shared package membership and ownership-cache invalidation. Distinct logical owners in independent domains are allowed; ambiguous unqualified lookup refuses to guess. Scoped namespace/dependency resolution, focused-root ownership and the hard-cut resource manifest/runtime changes remain. Deployment domains verified at `eef29541`: [Dune](https://github.com/AIArmada/dune/actions/runs/48551035652), [Laravel consumer](https://github.com/AIArmada/dune/actions/runs/48551035390), [evaluation](https://github.com/AIArmada/dune/actions/runs/48551035441). Subsequent `cf9a96ce`, `a75236b1`, `c20a6218` normalize arbitrary member auxiliary/database paths, add real scoped PHPStan mutation fixtures, and expose repository-qualified feature paths and Composer member identity in inventory/diagnostics; exact-head CI pending. W1 remains open; do not allow duplicate host namespaces until dependency-context analysis is correctly partitioned.
- W2.1 implementation: require the published independent no-comments workflow, remove the permissive comment guidance and fixture, and retain executable suppression detection. Exact-head CI required.
- W2.2 implementation: retire Action and API class-shape enforcement and type-category API policing; direct private feature dependencies remain prohibited. Add positive native Laravel contract tests and retain deterministic diagnostic/namespace checks. Explicit exported model identities are still W1 work; exact-head CI required.
- W2.3 implementation: remove scalar typing policy from AST gate, diagnostic registry, coverage and shipped resources; native weak typing is accepted without bypassing independent path and boundary rules. Consumer quality tools remain responsible for PHP typing policy. Exact-head CI pending.
- W1 incremental: native unqualified Laravel factory and seeder namespaces are recognized as member-relative auxiliary mappings in every discovered Composer manifest, not only the root or a specially configured host. Regression covers an explicitly declared nested application and rejects a noncanonical target. The full topology/dependency-context cutover remains outstanding.
- W5 incremental: remove the arbitrary test worker ceiling; validate positive platform-representable integers or `auto`, forward explicit counts unchanged, and preserve test inventory and receipt integrity. A fake-executor regression exercises 128 workers without spawning them and rejects invalid and overflowing values. Exact-head CI required.
- W2 incremental: literal single-statement INSERT/UPDATE/DELETE targets are recognized when the target is unambiguous. Exact matches to a foreign logical table declaration remain violations; same-owner raw SQL is unresolved physical-connection evidence. Complex/stacked SQL, dynamic SQL, and ambiguous targets remain unknown. Invalid tokenization is not itself proof of a schema mutation. Exact-head tests required.
- W2 incremental: retire the transaction-placement rule and its diagnostic/coverage entry. Native transactions are accepted regardless of class or directory; schema mutation and durable mutation analysis remain active. Existing conservative model-target inference remains until ownership proof is reworked. Static fixtures verify native placement without removing foreign-write or schema checks. Exact-head CI required.
- W2 incremental: remove the static route-shape rule and obsolete route parser rather than duplicating Laravel's router. Native grouped, ungrouped and provider-registered routes are accepted; remove tests solely enforcing retired syntax and preserve independent mutation, trait, namespace and runtime route tests. Runtime cache checks remain subject to W3. Exact-head CI required.
- W2 incremental: remove directory-based layer rules, model table declaration restrictions, generic footgun policy and package-global mutation policing from the AST gate. Retain namespace/path, development-only, package-to-host, private-feature and suppression checks. Retired fixtures now exercise native implementation choices as structural positives; unrelated boundary and write tests remain active. Existing PHPStan ownership proof still imposes conservative model/write restrictions until the coherent ownership schema and proof cutover. Exact-head CI required.
- W2 incremental: producer-level confirmed foreign write versus unknown identifier, separate report counts and nonblocking unknown-only gate; native same-feature writes no longer need a class declaration. Preserve conservative inference, schema and suppression checks. Exact-head tests required.
- [ ] W2: simplify AST architecture rules and PHPStan ownership analysis. Remove implementation mandates and corresponding code, services, diagnostic IDs, stale examples, cache metadata and rule coverage. Retain direct proven violations and separate unknown evidence; native relationship/pivot behavior is not rewritten. Test direct/aliased/inherited and cross-root imports, ownership conflict, actual foreign writes and ambiguous writes; verify no diagnostic disappearance through suppression.
- W3 incremental: feature discovery and AST checks no longer demand a generated module, generated base class or `parent::boot()` as the first statement. Native ServiceProvider registration and a manifest-only modular package are covered by a regression. Native cache verification now uses only Laravel route/config/service/package caches and compares route identity and expanded middleware. Removed custom platform preflight, route-origin instrumentation and nonempty-middleware policy; preserved bootstrap ordering, artifact verification and isolated cleanup. The generated runtime templates and custom scaffold commands have been removed. Optional scaffolds now create native service providers and development metadata. Consumer fixtures explicitly compose native providers, preserve host settings, and test operation without Dune and without runtime metadata. Exact-head CI and remaining obsolete manifest fields must be resolved before marking W3 complete.
- [ ] W3: eliminate mandatory generated runtime infrastructure. Replace scaffolds with minimal native Laravel providers/feature metadata, ensure normal app/package boot, route registration, configuration, extension composition and cache compatibility; no-dev install and no runtime Dune import. Remove obsolete templates/commands only after replacement paths are complete.
- W4 incremental: add read-only `feature:context` using the canonical catalog and exact repository-relative feature identity. Returns member coordinates, deployment domains, manifest, declared resources, local PHP/public files and the member test root without inventing test ownership; rejects short and traversal-like IDs. CLI docs, agent skill and regression aligned. Feature context also locates an owning feature by an exact existing PHP file or manifest path, with missing and noncanonical paths rejected. Dependency graph and proof classifications remain outstanding.
- W1/W4 incremental: inventory and feature context report deterministic production Composer dependency candidates, including locally declared `replace` and `provide` identities. Candidates are declarations, not proof of installed version selection; ambiguous candidates remain explicit and external requirements are outside local discovery. Scoped namespace resolution and Composer-resolution evidence remain outstanding. Exact-head CI required.
- [ ] W4: agent-first navigation and diagnostics. One root-qualified inventory, feature locate/context, ownership and dependency graph; deterministic JSON and concise human output. Separate proven violation, unknown and blocked tool analysis. Preserve existing behavior and tests; document no guarantee of static security. Agent tasks should be solvable using local feature context and familiar Laravel.
- W5 incremental: installation no longer owns Composer scripts or workflows, including a consumer workflow named dune.yml. The explicit CI command runs Dune checks and reconciled tests without relying on or modifying consumer script aliases. Real consumer fixtures own their workflow, database and app key. Dedicated custom-rule PHPStan configuration, consumer-owned ordinary PHPStan/Pint/Rector, optional tool dependencies and explicit fixture dependencies are implemented in a subsequent cutover. Exact-head tests required.
- [ ] W5: installation, quality and CI. No toolchain takeover, forced package version changes, arbitrary worker ceilings or consumer CI rewrites. Retain integrity of test discovery/reconcile and safe optional quality gates. Separate architecture from ordinary PHPStan diagnostics. Prove idempotence, dry-run nonmutation, paths, Boost-present/absent, standalone install and root-only monorepo install. Delete obsolete integration dependencies and artifacts once unused.
- [ ] W6: documentation, CLI help, evaluation tasks/oracles, AGENTS, Boost and published skills; align every registered rule and coverage record; remove superseded examples and parity goals. Keep docs and executable behavior synchronized at each mergeable checkpoint; no old policy in shipped resources.
- W6 agent context: remove fixed byte assertions from discovery tests. Keep the tests for publication, required guidance and reference resolution. Allow a resource to use the space its instructions require.
- [ ] W7: end-to-end acceptance: exact-head PHP 8.6/Laravel 13 CI, normal app, focused package, modular package, monorepo with multiple packages/hosts, native model events/pivots/inheritance, request scopes and optional integration, PostgreSQL 19 transaction/connection and prefix correctness; ensure invalid boundaries fail, unknowns remain visible, native code succeeds unchanged. Independent review against real downstream Commerce main and representative app (read-only dry-run, do not mutate or resume Commerce #117). Measure discovery time and agent context/task success; report empirical limitations, no invented performance targets. No merge until all waves and gates are verified.

## Regression evidence driving the redesign

Commerce #117 audits: https://github.com/AIArmada/commerce/pull/117#issuecomment-7585222630 and https://github.com/AIArmada/commerce/pull/117#issuecomment-7585611902. Examples: manual Eloquent lifecycle in f0dbdc74; Cart atomic transfer on wrong connection in c823313d; Tax autocommit lock regression in 59291ed7; optional packages/captive scoped dependencies in 50d497e0/5767a12f; model-extension tests removed in 91a0e8d4/6437f8e8; raw index prefix regression in 613b4309. These are regression scenarios for Dune design, not instructions to modify Commerce. Test framework-native positives and intentional foreign-boundary negatives in the same fixtures. Do not regress existing test discovery integrity, path safety or verified route/CI evidence.

## Completion

This document is the durable scope and decision register for the PR. Update it with exact commits, tests and blockers as waves finish. Never declare a wave complete solely from reduced diagnostic counts. All consumer-facing changes must be independently usable without chat history. Commerce #117 stays untouched; its disposition is a separate user decision after Dune is verified.
