# Dune: Laravel-native modular governance — rectification contract

Status: W0–W6 delivered. Two independent re-audits accepted remediation head `f8fcba9d` with no hard blockers; the remaining documentation correction is committed at `257d7cd4`. W7 remains open until all required CI checks pass on the final documentation-only merge candidate. Consumer upgrade/migration cleanup, comparative agent research and downstream adoption remain separate.

## Mission and decision hierarchy

Dune is a development-only agent navigation and modular architecture tool for ordinary Laravel repositories, standalone Composer packages and Composer monorepos. Laravel remains the implementation authority. Prefer idiomatic Laravel over inventing a Dune-specific ORM, container, event system, migration mechanism or runtime framework unless native Laravel hurts performance. Domain behavior, authorization, tenant isolation, concurrency, connection identity and transactional integrity are non-negotiable. Reduce cognitive load through locality, predictable ownership, clear public surfaces and deterministic discovery.

A structural violation is a proven contradiction of the declared architecture. Uncertainty is not a violation and is not proof of safety. Do not equate inability to statically prove a Laravel operation with incorrectness. Surface uncertainty separately with precise evidence and next verification steps. Never auto-repair by changing behavior, rewriting a test to accept lost functionality, disguising a call, or adding a wrapper merely to appease analysis. No compatibility modes, duplicate engines, legacy aliases, leftovers, backfills, baselines or suppressions.

## Target operating model

| Concern | Target |
| --- | --- |
| Feature identity and directory locality | Enforce consistent feature paths and Composer PSR-4 namespaces; keep related code together. |
| Public versus private cross-feature dependencies | Enforce declared public entry surfaces and detectable private dependencies; public surface may deliberately expose native Laravel types or models when appropriate. No mandatory DTO conversion. |
| Ownership | One responsible feature/package per declared logical resource in its workspace scope; identify resource owners in inventory. Reject duplicate claims and confirmed unauthorized foreign mutations. Do not demand enumerating every internal method/class as writer merely to prove syntax. Native table names, prefixes and connection selection remain Laravel concerns. |
| Unresolved dynamic dependencies or writes | Report evidence as unknown, not an automatic violation or a verified pass. Require appropriate behavioral verification; do not promise universal proof. |
| Laravel implementation | Native Eloquent models (including non-final, traits, inheritance, pivots, casts, touches, relationships, observers), native transactions on actual connections, DI/container, events, queues, routes, configuration, caches, filesystem, HTTP and migrations are valid. No universal action readonly/finality, model literal table/finality, API immutability, hand-written SQL requirements or service-location ban. |
| Quality and verification | Preserve consumer test inventory and execution integrity. Quality tools are independent from architecture proof; Dune enforces PHPStan Level 8 with only missingType.generics ignored; consumer owns Pint/Rector profiles, PHP/Laravel dependency versions and CI orchestration. Dune must not mutate or silently replace those choices. |
| Runtime | Dune has no production dependency or runtime requirement; use normal Laravel service providers and package discovery. No mandatory generated platform/cache/catalog/extension runtime when native mechanisms suffice. |
| Agent workflow | Discover source root, feature, owner, declared entry surfaces, context, tests and adjacent dependencies with concise deterministic tools. Worktree-safe, read-only queries first. Scaffolding optional, native, minimal and non-destructive. Use focused startup guidance with linked detail and require independent source comment review. |

## Repository topologies

1. Normal Laravel repo: root composer.json, app PSR-4, optional features under app/Features; native bootstrap/providers, routes, migrations, config and tests remain valid. A single-feature app may remain a focused root; no forced modularization of unrelated infrastructure.
2. Standalone Laravel package: root composer.json with src or custom PSR-4 mapping, native package provider, focused package or modular package. Composer package root is a first-class ownership identity; no App dependency or Dune runtime import. Testbench is optional.
3. Monorepo: one root Dune dev install; discover actual Composer source roots of root, packages, and explicitly declared workspace members/hosts (including nested paths, multiple hosts where configured). A package is not a feature and must not be flattened into host namespace. Root-qualified feature identity prevents ambiguous short names. No dependency on Commerce naming conventions. Use one canonical resolver for every topology, safe canonical paths, deterministic ordering, no symlink escape, overlapping/ambiguous namespace detection. Every declared production source root must exist as a directory. Canonical optional Laravel factory/seeder auxiliary directories may be absent when empty; existing files are scanned. Do not infer ownership across independent deployment domains simply because logical names match; require explicit workspace scope/identity where needed. Same logical table name in independent apps is allowed; duplicate claims within a shared ownership scope are not. Do not infer physical DB identity from a name.
4. Nonstandard but valid Composer paths, empty source roots and focused packages: detect explicitly, present actionable discovery errors, no hidden exclusions.


## Workspace and ownership data model

Implement the following as a single canonical schema and resolver, not separate app/package/monorepo engines.

### Discovery

- A workspace is the directory of the Composer manifest from which Dune is invoked. Root-only dev installation in a monorepo. Composer package identity and the normalized manifest-relative directory are the repository coordinates; never identify a feature solely by its short name or PHP namespace.
- The root Composer package is always a member. Discover local `packages/*/composer.json` members deterministically. Allow additional exact relative member directories through `extra.dune.workspace.members`; no recursive repository crawl, globs supplied by the consumer, symlink escape, vendor scanning, traversal, or guessed nested applications. Validate every explicit member; report missing or malformed manifests. Deduplicate the same canonical member rather than scan twice.
- Infer application vs package from that member's actual Laravel entrypoint and Composer metadata, not whether a class namespace happens to be `App`. A Testbench entrypoint does not turn a library into a deployed application. Do not assume one host per monorepo; root applications may coexist with packages and other hosts.
- Build each member's namespace map from its production Composer autoload declarations. Identify duplicate/overlapping source ownership or ambiguous namespace resolution within the same dependency context. Two independent Laravel apps can legitimately both use `App\\`; each is resolved in its own member graph. Do not use longest-prefix matching across unrelated deployment contexts. Use declared local Composer dependencies (and host package composition) to determine visibility, including explicit local replacement/provided package identities where actually resolvable; unresolved external dependencies are outside local feature proof.
- Dependency navigation distinguishes declared local candidates from observed Composer 2 installation metadata. Read each member's installed.json without executing vendor code; match the installed package name and canonical install path to a workspace member. External or mirrored installations are not proof that local source is loaded. A package installed from a local path may have evidence in the host's context as well as its own. Provider/replacement candidates remain explicit; neither metadata nor a declaration proves a fresh solver run, a matching version constraint, or PHPStan autoload isolation. Missing installations are unknown, not absent dependencies. A local namespace with no visible candidate is unknown; do not choose an invisible global prefix. All-host candidates still establish the forbidden package-to-host boundary.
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


## Canonical enforcement matrix

Keep blocking: development-only boundary, source path/namespace integrity, valid feature metadata and duplicate resource ownership, proven cross-feature private dependency and confirmed foreign durable write, no analysis suppression or misleading verification, safe filesystem/scaffold path handling. Keep package-to-host dependency isolation at the architecture boundary. Keep test discovery/reconciliation integrity. Keep the feature-map gate conditional: when a repository opts into `verify/feature-map`, validate the actual declared map structure; no universal map mandate.

Remove implementation-level mandates from the Dune architecture gate: strict-types, action-shape, api-shape, framework-type api-leak, literal/final model-table, transactionOwner, rawSql as blanket template policy, route-group shape, generic banned-footgun rules, and layer-direction constraints based solely on directory names or Laravel SDK types rather than dependency boundaries. These are not Dune-specific governance; PHPStan/Laravel/security tests or project-owned standards may independently reject actual bugs. Retain proven architecture violations and native quality verification rather than renaming retired rules into compulsory advisories. Do not conflate package global operations with proven forbidden host dependency. Preserve anti-bypass proof for retained cross-owner rules; do not wholesale convert an actual foreign write into an unknown. Do not maintain an inactive parallel old engine.

Source comment hygiene is a required [independent review step](../resources/boost/skills/dune-development/references/rules-and-remediation.md#source-comment-review) in the published agent workflow. Reviewers must justify each exception from evidence in the diff and affected code. The architecture gate continues to detect known suppression directives.

## Implementation and verification ledger

The governing decision is subtractive: Dune makes Laravel easier for agents to navigate, change and verify, without becoming a second Laravel implementation. Each rule must establish a mechanically defensible structural fact, not require a change to legitimate Laravel execution to make analysis easier. No finding is not proof of runtime safety.

- [x] W0: separate scope, baseline and acceptance contract, including concrete Commerce counterexamples.
- [x] W1: canonical Composer workspace topology, scoped logical resources, focused roots, native public exports and dependency-context partitioning implemented. Actual member entrypoints determine applications, with no special single-host configuration. Independent Composer/PHPStan contexts support duplicate host namespaces. Real two-application/shared-package acceptance passed at `fa0128fe` and `cb1bb76d`.
- [x] W2: remove implementation mandates and the runtime interpreter. Direct literal table/SQL/store and fresh native model evidence, confirmed foreign-boundary failures, distinct nonblocking unknowns, direct schema placement, namespace/private access and suppression checks remain. Five obsolete helper classes and their registrations were deleted in `bd818722`; `524d4c18` narrows model-instance and receiver proof, replaces interpreter-specific assertions with direct-boundary and native-positive regressions. Runtime callbacks, lifecycle methods, macros, dynamic dispatch, arbitrary SQL fragments and mutable model state are not statically simulated. Consumer behavioral tests are responsible for correctness. Full native structural acceptance and mandatory consumer Level 8 policy passed at `92d6edc1`.
- [x] W3: native optional scaffold, ServiceProvider composition, routes/config cache verification, no mandatory runtime module/registry. No-dev proof for normal application and package consumers passed at `cb1bb76d`.
- [x] W4: deterministic inventory, exact feature context, declared and observed Composer dependency evidence, context-scoped diagnostics and distinct unknown/blocker classifications implemented. Native acceptance and structured context diagnostics passed at `cb1bb76d`.
- [x] W5: consumer-owned scripts/workflows, mandatory PHPStan Level 8 with only `missingType.generics` ignored, reconciled tests with no arbitrary worker cap, idempotent and dry-run installation, tooling-purpose audit. All required native checks passed at `88c6c1de`. Optional Boost integration passed at `36b0438e` using Laravel MCP v1.4.0; [#22](https://github.com/AIArmada/dune/issues/22) resolved without security-policy relaxation.
- [x] W6: documentation, rules, coverage, managed skills, guidelines and deterministic evaluation fixtures are implemented, audited and verified. Independent source-comment and guidance re-audits accepted `f8fcba9d`; the identified testing-and-CI documentation drift was corrected at `257d7cd4`. No fixed context-byte ceiling. Comparative model efficacy is research [#11](https://github.com/AIArmada/dune/issues/11), not a merge condition.
- [ ] W7: required PHP 8.6/Laravel 13/PostgreSQL 19, application/package/monorepo, independent contexts, native runtime and production no-dev gates passed at `88c6c1de`. Independent final architecture and implementation acceptance and W6 are satisfied by the Round 2 reports and documentation correction. Remaining gate: verify all required native checks on the exact final merge candidate. Downstream adoption is [#23](https://github.com/AIArmada/dune/issues/23), not a merge condition. Do not equate an optional external dependency failure with a native Dune defect.

### Verification and continuation

- Laravel framework v13.46.0 resolves securely in the root suite. The optional Boost integration's transitive `laravel/mcp` releases were blocked by Composer advisories `PKSA-5q4v-xk3h-245g`, `PKSA-dy2g-9q4m-kp74`, and `PKSA-88pq-9bwm-q4nh`; no policy bypass or downgrade. The native application and Testbench fixtures now run independently.
- At `524d4c18`, [Dune](https://github.com/AIArmada/dune/actions/runs/48598317277): 257 component tests / 1616 assertions passed, Rector and PHPStan passed; Pint required a blank-line correction, subsequently committed. macOS, dependency-free and actual Composer context isolation passed. [Evaluation fixture](https://github.com/AIArmada/dune/actions/runs/48598315416) passed; not an independent agent trial. [Consumer](https://github.com/AIArmada/dune/actions/runs/48598315932) was blocked by Boost dependency resolution before splitting jobs.
- At `fa0128fe`, all native core acceptance lanes passed (257 tests / 1616 assertions). Optional Boost remained blocked by upstream MCP advisories.
- At `cb1bb76d`, the [test suite purpose audit](test-suite-audit.md) reduced 257 to 226 executed Pest cases, retaining distinct coverage and strengthening actual diagnostic identity checks. All native Dune and consumer jobs passed, as did fixture-only evaluation. Production source and dependency blobs are unchanged. At that revision independent review, measured trials and downstream executed gates were outstanding; the latter two are now follow-up issues rather than merge conditions.
- At `92d6edc1`, [tooling and documentation audit](tooling-audit.md) and mandatory Level 8 policy verified. [Dune](https://github.com/AIArmada/dune/actions/runs/48609354708) passed 226 tests / 1522 assertions, native PHPStan, Pint, Rector, macOS and isolated contexts. [Native consumer](https://github.com/AIArmada/dune/actions/runs/48609354865) application/package PostgreSQL 19 and no-dev passed; optional Boost blocked upstream. [Evaluation fixture](https://github.com/AIArmada/dune/actions/runs/48609355015) passed. Independent acceptance remains outstanding.
- Keep the PR ledger current with exact-head results. Do not equate reducing source size, retiring obsolete tests, or fixture-only success with complete acceptance.

## Final acceptance boundary (approved scope realignment)

Dune must stand on its own. PR #21's acceptance depends on the independent architecture, source-comment and implementation review of Dune itself, not proof of every consumer or comparative performance across AI models.

- [Dune CI at 88c6c1de](https://github.com/AIArmada/dune/actions/runs/48610239197): all jobs passed, including macOS and isolated Composer contexts.
- [Native consumer CI at 88c6c1de](https://github.com/AIArmada/dune/actions/runs/48610238757): both required native app and package jobs passed; optional Boost failed at upstream dependency resolution. Do not hide, bypass or report that job as passed.
- [Evaluation fixture at 88c6c1de](https://github.com/AIArmada/dune/actions/runs/48610238740): passed; no independent model-trial claim.

Independent reviewer handoff: review the complete diff against the PR baseline, not just recent commits. Check Laravel-native behavior, dev-only boundary, mechanically defensible ownership and dependency evidence, mandatory Level 8, test integrity, clean-cut removal of retired policy, minimal relevant tooling/docs, and source comments under the Dune-owned independent review policy. Report the exact reviewed SHA, evidence, actionable findings and verdict. Fix and verify genuine in-scope defects; do not broaden the PR into new framework features or revive retired rules. If code changes, obtain final independent review of the affected changes and required native CI on the final candidate. Keep W6–W7 open until that evidence exists. No merge before independent acceptance.

Separately tracked, non-blocking follow-ups:

- [#22: Optional Boost integration](https://github.com/AIArmada/dune/issues/22) — resolved at `36b0438e`; retain the real integration fixture and Composer security protection.
- [#11: Comparative agent research](https://github.com/AIArmada/dune/issues/11) — retain existing deterministic harness proof, do not claim empirical utility without actual independent trials.
- [#23: Downstream adoption](https://github.com/AIArmada/dune/issues/23) — separate consumer-owned PRs after the core release. Commerce #117 and all downstream repositories remain untouched.

No enforcement rules, tests, workflows, runtime behavior or security policies are changed by this acceptance-scope update.

## Independent audit remediation

Both independent reports reviewed `36b0438e` (all seven CI jobs successful). One approved with four low findings; the other requested changes. The more conservative verdict governs final acceptance.

| Finding | Disposition |
| --- | --- |
| Retired managed Pint/Rector files in existing consumer installations | Consumer upgrade/migration is explicitly excluded by the user. No retired files are shipped or generated on clean install; do not introduce an upgrade deletion path, migration routine or compatibility layer. Downstream adoption remains separate. |
| Stale `dune:check` coverage entry and check documentation | Corrected to the actual command and installer drift precondition. Coverage verifies registered rule IDs, actual CLI help commands and existing evidence paths. |
| Silently omitted production PSR-4 directories | Reject missing or non-directory production roots even alongside valid roots. Canonical optional Laravel database factory/seeder directories may be absent when empty; no existing source is excluded. |
| Resource evidence parsed from diagnostic prose | Use PHPStan RuleErrorBuilder metadata, carried through a small native PHPStan ErrorFormatter. The stock JSON formatter does not emit rule metadata; no prose-based owner inference remains. Rule identifiers still determine classification. |
| Invisible namespace fallback | No global longest-prefix fallback. Report unknown when a local candidate cannot be established in a visible context. Preserve the independently proven package-to-host prohibition; do not assert an unrelated private owner. |
| Feature-map specification gap | Document the conditional gate, only when a map is present. |
| Low findings: context labels, vendor directory paths, diagnostic exit wording, shell comments | Context labels printed; quoted Larastan include paths and configured vendor directory used by Pest; corrected exit wording; removed four narrative shell comments. |
| Previously unreviewed verification surface | Author inspected VerificationHarness, ProcessExecutor/ProcessRunner, TestInventory, VerificationMap and CLI entry point; reuse the strict regular-file evidence reader for the ordinary test run. Both Round 2 independent re-audits accepted the affected execution and evidence changes at `f8fcba9d`. |
| Judgment-call design smells | No speculative refactoring solely for file size or aesthetic preferences; preserve the bounded native framework objective. |

Remediation revisions: `9406c872` (substantive fixes), `c5d1a400` (metadata callback and formatting correction), `7572945a` (fixture dependency declarations and strict execution evidence), `f8fcba9d` (final reviewed remediation head). The initial correction exposed two fixtures that assumed undeclared packages were visible; corrected their declared-dependency evidence and retained the package-to-host negative control. Required checks must pass at the final head. No downstream repositories changed, no runtime inference interpreter reintroduced, no security advisory ignore.

### Round 2 acceptance (2026-12-11)

Two independent re-audits at `f8fcba9d8ef836b9a5b8bf25643adb97280f91aa3e81e6e6ac05aa9362e7a694` approve the affected changes with no hard blockers, subject to exact-head native CI. The supplied reviewer reports record 228 Pest cases / 1552 assertions, doctor/check success and clean structured diagnostics; those local results are reviewer evidence, not a new local execution by the PR author. Source-comment, security, clean-cut and mandatory Level 8 reviews passed. The live Actions job list confirmed six successful jobs and one queued macOS job at that revision ([Dune](https://github.com/AIArmada/dune/actions/runs/48616184521), [Laravel consumer](https://github.com/AIArmada/dune/actions/runs/48616184479), [Evaluation fixture](https://github.com/AIArmada/dune/actions/runs/48616184604)).

The remaining documentation mismatch in `testing-and-ci.md` was corrected at `257d7cd4` against the actual `Runner::check()` drift precondition. The unchanged low-priority hardening observations (caller-validated symlink paths, installer write race and partial-sync failure, scaffold path segment policy) are accepted residual risks for the trusted local development workspace, not claims of universally hardened filesystem operations. No speculative refactor, runtime change, consumer migration or security bypass is introduced. The final candidate requires fresh exact-head CI; prior green checks are historical evidence only.

## Regression evidence driving the redesign

Commerce #117 audits: https://github.com/AIArmada/commerce/pull/117#issuecomment-7585222630 and https://github.com/AIArmada/commerce/pull/117#issuecomment-7585611902. Examples: manual Eloquent lifecycle in f0dbdc74; Cart atomic transfer on wrong connection in c823313d; Tax autocommit lock regression in 59291ed7; optional packages/captive scoped dependencies in 50d497e0/5767a12f; model-extension tests removed in 91a0e8d4/6437f8e8; raw index prefix regression in 613b4309. These are regression scenarios for Dune design, not instructions to modify Commerce. Test framework-native positives and intentional foreign-boundary negatives in the same fixtures. Do not regress existing test discovery integrity, path safety or verified route/CI evidence.

## Completion

This document is the durable scope and decision register for the PR. Update it with exact commits, tests and blockers as waves finish. Never declare a wave complete solely from reduced diagnostic counts. All consumer-facing changes must be independently usable without chat history. Commerce #117 stays untouched; its disposition is a separate user decision after Dune is verified.
