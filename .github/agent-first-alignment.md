# Agent-first alignment and implementation handover

Status: proposed engineering roadmap; current enforcement remains normative until an implementation and its adversarial gates pass. This document is a development record, not a second consumer rulebook. Baseline: Dune main `bf3ed028af5ff5ab98835900a0a6884f3cd9361e2bf7dcf004d38f960d4d3aa7`.

## Mission

Dune is an agent-first, deterministic architectural framework for Laravel. Laravel provides the runtime; Dune makes architecture discoverable, predictable and mechanically verifiable. The goal is to minimize architectural ambiguity and the number of decisions an agent must make, not maximize restrictions, human convenience or compatibility with every possible Laravel pattern. A valid Laravel mechanism is not automatically a valid Dune mechanism. One canonical path per responsibility, no alternative enforcement engines.

Dune remains a development-only dependency for applications, focused libraries, modular packages and Composer monorepos. Generated consumer runtime code must remain self-contained with no production dependency on Dune or Boost. Optional Boost uses the same canonical context as native installation.

## Baseline findings and disposition

| Surface | Observed implementation | Decision |
| --- | --- | --- |
| Feature identity, boundaries and pure APIs | Catalog/CatalogSet, Architecture AST, generated CatalogScanner | Retain; strengthen diagnostics and agreement between static/runtime catalogs. |
| Concrete named writers | Catalog rejects abstract writer declarations; OwnershipRule matches exact declaring class | Retain default. Never make an abstract Eloquent base concrete to satisfy a manifest. Audit native lifecycle boundary before any change. |
| Model identity | Architecture and OwnershipRule require literal tables or finite package config match (ConfiguredTable); final models, no retargeting/touches | Keep final concrete models and no retargeting. Investigate a single provable deployment mapping; do not broadly authorize arbitrary getTable(). |
| Transactions | OwnershipRule restricts recognized connection transaction methods to Actions | Retain business orchestration in Actions. Assess whether a narrowly bounded native persistence invariant actually requires a second transaction location, with proof and tests; otherwise retain the rule. |
| Action shape and dependency resolution | Architecture requires final readonly and prohibits service location in Actions | Retain. Audit traits, framework hooks and canonical injection paths; no opaque callbacks to hide writes. |
| Layer direction and host isolation | Architecture checks provider boundaries, external I/O, App references and host globals | Retain; no Commerce assumptions or Laravel host coupling. |
| Routing, verification maps and cache parity | Architecture, RouteGroupCheck, RouteSnapshot, VerificationMap, VerificationHarness | Retain. Review diagnostic specificity and actual runtime behavior, not merely syntax. |
| SQL, builders, cache and filesystem | OwnershipRule, callable rules, SqlSafety, BuilderMacroInventory | Preserve existing fail-closed protection; improve proofs only when mechanically sound. |
| Strict types, PSR-4, hygiene, suppression, test discovery | Architecture, TestInventory, Runner | Retain structural checks; evaluate comment remediation for information loss rather than allow unbounded narration. No skip/ignore/exclusion loopholes. |
| Agent context and installation | AgentResources, Installer, native and Boost templates | Keep one canonical content source and short bootstrap. Provide concrete repair path per diagnostic, including failure cases requiring explicit design review. |
| Rule evidence | resources/rule-coverage.json | Keep machine-readable limitations; audit every rule against actual checks and positive/negative tests. |
| Empirical agent evaluation | tools/evaluation/run.php, tasks.json, oracle.php, integrity.php, EvaluationTest | Existing four context arms and two tasks provide infrastructure, not evidence of improvement. Extend to compare architectural policies and outcomes, not just context availability. |

Case study (not a consumer dependency): a Laravel package can need quiet Eloquent writes, same-connection reference locks, atomic dependent deletion, lifecycle vetoes and after-commit invalidation. Current exact-class writer proof and Action-only transactions expose tension. Moving parent::save/delete into opaque callbacks or inventing wrappers merely to appease analysis is not a solution. Preserve domain behavior; a direct public model mutation contract may be intentionally retired only with explicit consumer approval and equivalent tests. No business-specific exceptions enter Dune.

## Decision protocol for each rule

Record rule ID, goal, agent decision space, accepted canonical shape, rejected alternatives, AST and PHPStan proof, runtime invariant (if any), source and tests, threat/escape analysis, scope across project types, and cost. Classify retain, strengthen, replace or remove. Replace only if the alternative is at least as predictable and demonstrably safe. A pending design or unknown receiver is not permission. Reject rules that cannot be explained to an agent with a single recommended remediation without changing business behavior. If evidence is insufficient, retain current enforcement and document the limit. Explicitly distinguish static authorization proof from runtime domain correctness.

### Candidate A: deployment table identity (priority)

Start with Laravel's connection prefix and literal logical table names. Determine whether this covers real package needs without any rule change. For genuine per-package mapping, specify ONE finite or constrained deployment-time mechanism, not arbitrary computed names: immutable after bootstrap, same resolution for models, query builders, migrations, ownership diagnostics and runtime catalog. Require canonical identifier validation, qualification/normalization matching PostgreSQL, collision detection across all loaded owners, and connection/schema identity. Keep logical ownership globally unambiguous; do not infer authorization from a string prefix. Reject unprovable runtime config mutation, unknown maps, arbitrary concatenation, setTable/from retargeting, aliases, case/truncation/schema collisions, and independently installed package conflicts unless the actual supported validation can establish them. Prove startup/cache/worker behavior and no-dev installation. If a proof requires a runtime Dune dependency or cannot be implemented safely, retain the current rule. Decide whether the current finite match is replaced or retained only as the same canonical mechanism; no parallel configuration schemes or compatibility shims.

### Candidate B: native persistence lifecycle (priority)

Model the initiating authorized Action separately from Laravel's internal execution and from data integrity safeguards. Keep concrete final models, explicit concrete writers, pure feature APIs and Action-owned use cases as defaults. Inspect inherited/trait-provided save/delete, performInsert/performDeleteOnModel, quiet methods, events and vetoes, saveOrFail, destroy, relation create, upserts, mass operations, direct query/SQL, transaction nesting, locks and retries. Prefer a concrete owner writer using native Eloquent without callbacks, preserving lifecycle semantics. Determine whether direct public model mutations can be prohibited consistently without a consumer security regression; do not invent an exception for all models. Only if essential, design one narrowly declared, statically provable lifecycle/persistence invariant mechanism with explicit operation/target, immutable connection, no hidden cross-feature writes, and clear runtime semantics. No general abstract writers, arbitrary inheritance, blanket persistence transactions or callback-based proof bypass. Require proof for every reachable target and invocation; unknown subclasses, method overrides, trait shadowing, dynamic dispatch and indirect calls fail closed. If this cannot be proven, retain the existing rule and specify the explicit Action-only consumer cutover. Do not change the public manifest format until the design is reviewed; if a schema change is approved, hard cutover the scanner, static catalog, templates, docs and fixtures together.

## Implementation waves and progress ledger

- [x] W0a: inspect current main architecture, ownership, configuration, agent publishing, evaluation and rule coverage; commit mission alignment and synchronized guidance. Baseline sources identified above.
- [x] W0b inventory slice: mapped all 29 coverage entries and 20 registered rule IDs to baseline sources and existing fixtures; fixed stale toolchain version text; exact-head full verification and deeper proof review remain pending.
- [x] W1a fixture implementation: native Laravel connection prefix, real migration, literal owned query-builder and Eloquent writes, rollback plus negative arbitrary getter control. Verification pending; no policy change.
- [ ] W0b: exhaustive per-rule inventory with exact line/test evidence and clean baseline of unit, PHPStan, consumer, PostgreSQL and evaluation smoke; record each rule disposition and known proof limits. Review source beyond the initial targeted inspection.
- [ ] W1: produce executable generic reproductions for candidate A and B, including lawful Laravel behavior that current gates reject and unsafe examples that must continue failing. Compare unchanged Dune to the proposed canonical pattern; approve the selected design before broad implementation. Keep current diagnostics until then.
- [ ] W2: implement selected table identity solution across ConfiguredTable (or its single replacement), Architecture, OwnershipRule, Catalog/CatalogSet, generated CatalogScanner and ownership cache invalidation. Include deterministic diagnostics, model/query/migration parity and cold/warm cache checks. If no new mechanism is necessary, document and test the canonical native pattern instead.
- [ ] W3: implement selected native persistence boundary across manifest validation, writer inference, AST/PHPStan checks, callable protections, transaction ownership, generated runtime scanner and consumer fixtures. Preserve exact current policy where no proven improvement exists. Include PostgreSQL two-connection concurrency, rollback/veto/quiet behavior, after-commit ordering, nested transactions and owner/connection identity.
- [ ] W4: apply retained-rule improvements: deterministic resource/writer/feature discovery, rule-specific diagnostics (actual target, owning feature, authorized writers, path/line, canonical remediation), focused machine-readable inventory if current commands cannot supply needed context. Keep one rule registry and one enforcement authority; do not duplicate generic analyzers. Audit route/host/API/action/comment/verification rules and update positive/negative fixtures.
- [ ] W5: reconcile all docs, CLI rules, coverage registry, canonical skill and guideline, native/Boost outputs, scaffold templates, bootstrap, migration and verification protocols. Run install/sync twice, assert no drift, consumer instructions preserved and no-dev production boot/cache/migration succeeds. No legacy mode.
- [ ] W6: extend agent evaluation with table configuration, lifecycle deletion/reference insertion, cross-feature ownership, transaction errors and ambiguous task remediation. Freeze tasks and independent oracles before trials; retain context arms, additionally compare baseline vs revised policy with same models, prompts, budgets, tools and environment. Randomize/counterbalance assignments, isolated workspaces, hidden acceptance checks and integrity validation; track first-pass correctness, final success, invalid edits, security regressions, steps/tool calls/tokens/time (where adapter reports them), and human interventions. Require no new accepted unsafe cases, no broken oracle, no empirical claims from smoke alone. Pre-register trial counts and decision thresholds before real runs; report per-task/model rates and uncertainty, including failures and missing measurements. No invented benchmark numbers.
- [ ] W7: independent adversarial review, counter-audit, fixes; full exact-head CI and consumer adoption proof across app, focused/modular packages and monorepo. Re-run all gates after final changes. Confirm zero production Dune imports/dependencies, no Commerce-specific rules, no suppressions/legacy/backfill, no parallel implementations, no unexplained enforcement regression. Only then consider merge.

Update this ledger and PR description with exact commits, tests, decisions, contradictions, blockers and residual proof limitations. A checked item requires evidence; pending CI is not green. Independent review can challenge decisions, but not silently weaken hard invariants.

## W0b rule inventory (baseline inspection; verification pending)

Source and fixture anchors below refer to the initial PR head `dfcbe64304ff42b4a2865fbdc2e82bb6f4f13e43b6d937f6d6e20bbc4c0578b9`; they are stable for review, not a second rule registry. Active rules remain `Architecture::RULES` (src/Architecture.php:47–67), and coverage remains resources/rule-coverage.json. This inventory covers all 29 coverage entries and all 20 registered architecture rule IDs. Status is a disposition, not a claim of full proof.

| Coverage entry / rule | Source anchor | Existing fixture anchor | Disposition and remaining proof |
| --- | --- | --- | --- |
| feature-manifest / manifest, namespace-path | Catalog.php:54–145; Architecture.php:333–340 | ArchitectureTest.php:322,1393 | Retain; compare generated scanner and static errors for identity, class loading, extensions, duplicate keys and roots. Improve actionable errors. |
| feature-isolation / feature-private | Architecture.php:432–485 | ArchitectureTest.php:58,234,282,566 | Retain; audit computed names and relative PHPDoc resolution; avoid declaring dynamic dispatch proven. |
| single-writer / architecture.writeOwner | OwnershipRule.php:518–653,761,1245–1308; CatalogSet.php | ArchitectureTest.php:128,297,308,399,1756,1965,2078,2201,2566,2703,2949 | Retain fail-closed. Candidate B tests must cover native lifecycle, explicit receiver proof and opaque calls; candidate A must resolve logical identity without collision. |
| action-shape | Architecture.php:348–349 | ArchitectureTest.php:104,649 | Retain final readonly and explicit injection. |
| action-transactions / architecture.transactionOwner | OwnershipRule.php:315–338 | ArchitectureTest.php:422,1069; consumer.sh:129–164 | Retain business transaction boundary; candidate B only with proven safety. |
| models / model-table | Architecture.php:361–384; ConfiguredTable.php; OwnershipRule.php:1245–1308 | ArchitectureTest.php:170,225,1048,1145,1190,1756 | Retain literal/final default, finite match only as already enforced. Test native connection prefixes before considering more config. |
| observers-and-entrypoints / architecture.writeOwner | OwnershipRule.php:340–382 | ArchitectureTest.php:128,1069 | Retain; verify indirect lifecycle effects and event vetoes rather than claim semantic proof. |
| routes / route-group | RouteGroupCheck.php; Architecture.php:47–67 | ArchitectureTest.php:193,480,1338,1932,2310,2402,2442,2468,2495,2657 | Retain; effective middleware and runtime snapshot checks complement each other. |
| extensions / manifest | Catalog.php:104–133; generated CatalogScanner | ArchitectureTest.php:180,322,1422 | Retain; runtime discovery and registration need consumer coverage. |
| public-api / api-shape, api-leak | Architecture.php:346,387,441,469,485,493–496 | ArchitectureTest.php:58,234,453 | Retain; arbitrary nested third-party object mutability remains outside proof. |
| platform / layer-direction | Architecture.php:445,465,473–479 | ArchitectureTest.php:104,335,1422 | Retain; no manual wiring, dynamic runtime registrations require tests. |
| platform-cache | Runner.php:446 onward | CacheCheckTest.php; consumer.sh | Retain; real cache parity and fresh runtime boot. |
| host-adapters / layer-direction, api-leak | Architecture.php:438,490–524,614 | ArchitectureTest.php:234,361,683,2057 | Retain; explicit adapter contracts and recognized SDK boundaries. |
| host-parsing | No generic semantic checker | Project-specific tests | Judgment; require boundary tests rather than pretending semantic validation is statically proven. |
| package-host | Architecture.php:456,611 | ArchitectureTest.php:95,785; package-consumer.sh | Retain; prohibit host global mutation and App imports. |
| php-strict / strict-types | Architecture.php:inspect | ArchitectureTest.php:159,886 | Retain; scanned runtime/auxiliary coverage, not test fixtures. |
| footguns / banned-footgun, architecture.rawSql | Architecture.php:356,418,527,604–608; SqlSafety.php; OwnershipRule.php:287–313 | ArchitectureTest.php:361,649,696,1584,1884,2160,2837 | Retain; evaluate opaque SQL/runtime behavior honestly. |
| comments / comment-hygiene, no-suppression | Architecture.php:541,681 onward | ArchitectureTest.php:104,180,991,1003 | Retain no-suppression; document transfer of substantive contract information before deleting narrative. |
| no-legacy / banned-footgun | Architecture.php:527 | ArchitectureTest.php:225 | Retain; class aliases are mechanically detectable, redundant wrappers and dead paths require review. |
| toolchain | Installer.php:89,150,296,348; Runner.php:110–196 | ArchitectureTest.php:81,116,267,517,662,742,1601; TestInventoryTest.php | Retain; corrected obsolete version assertions in coverage and README. Composer is version authority. |
| conversion-routes | RouteSnapshot.php; Runner.php:590–643 | RouteSnapshotTest.php; consumer.sh | Retain exact route identity comparisons, runtime checks for groups. |
| conversion-runtime | Scaffolder; consumer protocol | ArchitectureTest.php:1123,1422; consumer.sh | Judgment; require real no-dev and domain behavior evidence. |
| feature-map | VerificationMap.php | VerificationMapTest.php; consumer.sh | Retain structural validation; does not prove all features are mapped. |
| verification-harness | VerificationHarness.php | VerificationHarnessTest.php; consumer.sh | Retain artifact/cleanup integrity; caller sandbox remains explicit. |
| boost | AgentResources.php; canonical resources | BoostResourcesTest.php; AgentResourcesTest.php; consumer.sh | Retain optional integration and source parity. |
| ratchet-and-exceptions | No general waiver mechanism | ArchitectureTest.php:991 | Retain; no implicit exception or baseline suppression. |
| empirical-guidelines | tools/evaluation/run.php, tasks.json, oracle.php, integrity.php | EvaluationTest.php; evaluation-smoke.sh | Extend controlled evaluation, no efficacy claims from smoke. |
| development-only | Architecture.php:check/inspect | ArchitectureTest.php:214,348; consumer.sh | Retain; runtime no-dev proof, dynamic reference limits. |
| schema-mutation / architecture.schemaMutation | OwnershipRule.php:315–338 | ArchitectureTest.php:422,551,869,1884 | Retain; migration-only, recognized raw SQL and schema calls. |

### W1a native prefix experiment

Added a PostgreSQL consumer test using a unique, named connection prefix with the existing literal `table:greetings` declaration. The real migration, owning query-builder Action, final Eloquent model and separate owning rename Action must agree on the physical table; a rollback must remain isolated. Added a negative AST control for arbitrary prefix concatenation in a modular model getter. No runtime policy change and no assumption that per-package prefixing, arbitrary names or cross-connection collision detection are solved. The experiment's success or failure will determine the next design decision.

## Acceptance gates

1. Every current rule is accounted for and every changed rule has one documented canonical remediation.
2. AST, PHPStan, runtime catalog and generated context agree; no successful mutation by an undeclared or foreign writer in the supported proof model. All prior negative fixtures remain rejected unless an independently justified replacement proves the same safety property.
3. PostgreSQL 19 and Laravel 13 real consumer tests verify data integrity and atomicity; no altered domain semantics merely to obtain a green static check.
4. Dune remains generic, dev-only, native without Boost, optionally Boost-integrated, with standalone and monorepo coverage. No dependency on any consumer.
5. Full exact-head `composer ci`, consumer/no-dev workflows, agent-resource sync/doctor, evaluation smoke and independent review complete. Actual agent efficacy requires real controlled trials; report it separately and do not claim it from automated fixtures.
6. Merge only after review of the selected policy and complete verification. Commerce PR #117 is a separate consumer effort; do not repin or modify it from this PR.

