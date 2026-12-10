# Test suite purpose audit

## Decision standard

A test must protect a distinct Dune responsibility, a demonstrated regression, or a necessary end-to-end acceptance boundary. Keep native Laravel behavior, positive and negative controls, meaningful failure identities, and actual filesystem/Composer/process/DB evidence. Consolidate equivalent assertions; remove retired rule policy, redundant variants, tests of third-party internals rather than Dune, and incidental formatting assertions. Do not remove distinct failure cases merely to meet a test-count or time target.

This audit covers all 12 Pest files, supporting fixtures and three CI workflows at `fa0128fe`. Changes are in `871305c9` and `cb1bb76d`. Production source, executable commands and Composer requirements are unchanged.

## Suite-by-suite disposition

| Suite or fixture | Decision and distinct purpose |
|---|---|
| ArchitectureTest | Consolidated repeated native acceptance and installer checks. Retained feature identity, manifests, collisions, exact exports, private boundaries, confirmed ownership and explicit unknowns, host/package isolation, Composer contexts, source and symlink safety, dev-only placement, scaffolding nonmutation, installation drift, cache invalidation, CLI diagnostics and blocker behavior. |
| AgentResourcesTest | Retained resource selection, publication, idempotency, drift, deselection and preservation of consumer content; malformed markers, invalid paths and unsafe deletion/write checks protect distinct operations. |
| BoostResourcesTest | Retained actual managed resource paths and required instructions; trimmed brittle incidental wording assertions. |
| CacheCheckTest | Retained route/cache execution, host selection, cleanup and native runtime context; added explicit rejection of package selection as application. |
| EvaluationTest | Retained fixture/control validation, treatment isolation, protected files and oracle positives/negatives. Scripted fixture success is not a measured independent model trial. |
| QualitySeparationTest | Retained independence from optional consumer quality tools and correct classification of unexpected PHPStan failures. |
| RouteSnapshotTest | Retained route identity, multiplicity, middleware order, named/unnamed normalization and malformed snapshot rejection; these are distinct semantics of comparison. |
| RuleCoverageTest | Retained alignment of shipped rules, guidance, registry and evidence references; absorbed remediation completeness assertion from ArchitectureTest. |
| SqlSafetyTest | Retained direct lexical read/write distinctions, named bindings, quoted identifiers, ambiguity and literal mutation target extraction. Moved SQL-specific assertions here rather than testing SQL parsing through unrelated architecture cases. |
| TestInventoryTest | Retained actual discovery, receipt, dataset identity, sharding, worker forwarding and reconciliation integrity, including filtered, omitted, failed, skipped, risky and incomplete executions. Trivial consumer fixture bodies are intentional when testing the receipt/discovery engine, not claims about business logic. |
| VerificationHarnessTest | Retained step order, evidence freshness, dry run and cleanup. |
| VerificationMapTest | Retained required sections, visible evidence, comments/fences, invisible content, symlink rejection and gate behavior; removed 18 equivalent Markdown grammar variants delegated to CommonMark. |
| consumer.sh | Retained ordinary Laravel app, actual PostgreSQL 19, native transaction/model events and quiet operations, lock/connection/prefix semantics, route/cache parity, native composition, no-dev and CLI controls. Negative diagnostics now identify the injected file as well as the rule; an unrelated existing unknown cannot satisfy the control. |
| package-consumer.sh | Retained real Testbench, focused/modular packages, nested app, no-dev and test discovery/sharding/status negatives. Removed duplicate successful executions, keeping a complete Composer CI after package tests are added, cache integrity, two-worker shards and explicit negative controls. |
| context-fixture.php / context-isolation.sh | Retained two independent real Laravel applications with overlapping App namespaces and shared package. Strengthened exact installed package identity and observed context checks, exact foreign diagnostic (file, context, owner, resource, rule), clean result after removal, per-host native routes/cache and no-dev. |
| boost-consumer.sh | Retained actual optional Boost integration; dependency failure is not a reason to delete the test or ignore an advisory. |
| evaluation-fixture-adapter.php / evaluation-smoke.sh | Retained deterministic fixture orchestration and independent oracle checks for correct/incorrect repairs; no claim of independent agent performance. |
| workspace-smoke.php | Deleted temporary dependency-free duplicate after full supported PHP dependency resolution returned. Transferred unique active root-only dependency placement, ambiguous namespace and package-as-host controls into retained suites. Real context fixture supplies stronger installation evidence; obsolete special application configuration no longer warrants a separate legacy smoke case. |
| macOS CI lane | Retained distinct platform/path evidence. |

## Architecture consolidation register

36 standalone definitions left ArchitectureTest; four were moved to dedicated suites, 32 were eliminated as independent cases. Extraction of a named-binding assertion adds one dedicated SQL case, for a net reduction of 31 executed Pest cases.

| Removed or moved cases | Why / retained proof |
|---|---|
| Generic valid feature boundary and ownership; duplicate logical ownership across modular roots | Stronger focused/domain-aware positive and collision cases already cover the contract. |
| Native package table inference and debug policy; literal/configuration-backed package getter; application table override and consumer alias policy; native model definitions independent of resource declarations; configurable modular package tables | Combined rich native model acceptance; direct known and unknown mutation controls and real native consumer remain. |
| Abstract native classes without generated provider; native provider/deferred routes; mass assignment and provider boot | Native provider-free fixture, optional scaffold and actual consumer integration cover Dune's boundary. |
| Prefix preparation/callable construction; native grammar and temporary prefixes; overridden lifecycle connection accessors; parent mutations inside trait transactions | Retired interpreter behavior does not need its permutations. Retained preparation/read, opaque mutation, lifecycle and actual connection/transaction proof. |
| Native process execution/container resolution; Laravel and PSR container injection; external execution in native locations; environment/model guard; consumer typing and auxiliary implementation | Consolidated native DI/public contract and model fixtures. Dune no longer mandates these implementation shapes. |
| Model inheritance, unguard receivers, global aliases, namespaced calls, external runtime boundaries and symmetric layers; native helper functions/provider adapters; namespace helpers across Composer layouts; model trait guard calls; package traits without inferred receivers; transitive trait behavior | Obsolete layer/lifecycle inference permutations. Retained actual namespace, dependency, native trait/model and consumer behavioral tests. |
| Custom test-step order; all Pest aliases/filtered/custom steps; project-owned architecture scripts; JSON object/array shapes | Stronger byte-for-byte consumer Composer preservation verifies all of these together. |
| No generated CI workflows or change to consumer CI; static repository workflow trigger/worker-limit check | Real installation/consumer workflow preservation and executable worker forwarding cover behavior, not incidental YAML structure. |
| Manifest-only ownership cache invalidation | Retained combined model resource/manifest hash and fresh PHPStan result regression. |
| SQL read shapes vs modifying CTEs/stacked statements; SQL comment columns vs comment statements; literal SQL mutation targets | Moved to SqlSafetyTest. |
| Remediation guidance for every rule | Moved to RuleCoverageTest. |

The direct query-builder evidence test now runs one PHPStan analysis rather than four and asserts the exact affected files, lines and rule identifiers. Removed the third-party Capsule prefix API existence probe, not the Dune Capsule boundary assertion.

## Verified outcome

| Metric | Baseline fa0128fe | Audited cb1bb76d |
|---|---:|---:|
| Executed Pest cases | 257 | 226 |
| Assertions | 1616 | 1507 |
| Architecture test definitions | 133 | 97 |
| ArchitectureTest.php bytes | 203785 | 158927 |
| Tracked files under tests/ | 20 | 19 |
| Tracked bytes under tests/ | 401324 | 350136 |
| Observed Pest duration | 45.09s | 37.87s |

Durations are observed CI runs, not a controlled benchmark. The first consolidation revision exposed two malformed JSON strings in new fixtures; both were corrected before final executable verification.

At `cb1bb76d`:

- [Dune CI](https://github.com/AIArmada/dune/actions/runs/48602673952): PHP 8.6, Pint, Rector, PHPStan, 226 tests / 1507 assertions, macOS and real context isolation passed.
- [Native consumer CI](https://github.com/AIArmada/dune/actions/runs/48602673848): normal Laravel application and package consumer passed, including actual PostgreSQL 19, native route/cache and production no-dev. Optional Boost remains blocked by upstream Laravel MCP security advisories; no bypass.
- [Evaluation fixture](https://github.com/AIArmada/dune/actions/runs/48602673832) passed. This is not independent agent evaluation.
- Compared Git tree identities before and after: all src/, bin/, composer.json and composer.lock blobs are identical.

All audited native acceptance gates remain in force. This is a purpose-based author audit, not a mathematical minimality claim, mutation score or independent reviewer certification. Independent source and final architectural review remain PR #21 acceptance requirements. Independent model trials are a separate research follow-up ([#11](https://github.com/AIArmada/dune/issues/11)), not a merge condition.
