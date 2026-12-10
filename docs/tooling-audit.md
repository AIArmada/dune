# Tooling and documentation purpose audit

Scope: Dune development tooling, scripts, workflows, consumer-facing documentation and managed agent resources, following the test-purpose audit. Baseline `029dc98a`; executable audit revision `92d6edc1`. Every retained capability must support navigation, enforce a declared policy, or verify an actual native behavior; generic wrappers and redundant guidance are not sufficient.

## Mandatory consumer quality policy

The canonical managed PHPStan profile and per-context execution enforce level 8 with only the following explicit ignore:

```neon
parameters:
    level: 8
    ignoreErrors:
        -
            identifier: 'missingType.generics'
            reportUnmatched: false
```

The unmatched setting is specific to this identifier. No consumer baseline, lower level or other ignore list is imported. Native PHPStan errors are violations with their own identifier, location and Composer context. Internal/unidentified failures are blockers; unresolved Dune ownership evidence remains unknown. Installed Larastan remains available. The gate covers discovered production roots and canonical auxiliary PHP paths; generated caches are excluded and the Pest suite is independently reconciled, not type-checked by this profile. Consumer CI must invoke Dune's gate; Dune does not rewrite consumer workflows or control commands outside it.

## Tool and script disposition

| Capability | Decision and purpose |
| --- | --- |
| Installer, managed profile, agent publishing and drift checks | Retain. One canonical generator; check exact installed resources and reject drift. |
| Inventory, owner lookup, feature context, diagnosis and explain | Retain. Provide concrete agent navigation and context-scoped evidence. |
| Architecture, analyse, check and ci | Retain. Distinct architecture inspection, mandatory native PHPStan execution, combined gate and complete verification. |
| Install/sync | Retain deliberately as initial/update operations sharing one implementation; no compatibility engine. |
| Optional native scaffold | Retain. Non-destructive starting points using Laravel conventions. |
| Route snapshot/comparison and cache check | Retain. Actual route registration, middleware and runtime cache parity; not a simulated router. |
| Tests, TestInventory and sharding reconciliation | Retain. Actual Pest identity, dataset and execution evidence; no artificial worker limits. |
| VerificationMap and VerificationHarness | Retain. Optional structured user journeys, fresh evidence, command status and cleanup. |
| Rules and coverage | Retain. Compact rule discovery versus machine-readable evidence boundaries. |
| bin/dune, analysis-autoload, route-snapshot and test-discovery | Retain. Thin CLI, isolated Dune loading, actual Laravel route metadata and Pest identities respectively. |
| Repository-only evaluation tools and fixtures | Retain. Protected trial trees, fixture validation and separate oracle support measured independent agent trials. Fixture success does not establish agent performance. Excluded from distribution. |
| lint, format, refactor, ci:prepare, duplicate test CLI alias | Delete. Native Pint/Rector/Composer already own the wrapped operations; use ci or tests explicitly. |
| Root Composer scripts and quality profiles | Consolidate. Only test, ci and quality scripts; Pint and Rector are direct repository development checks. Delete duplicate root phpstan.neon. |
| Consumer fixtures | Delete unrelated Pint/Rector dependencies, configs and repeated wrapper executions. Retain native app, package, PostgreSQL, independent-context and no-dev controls. |
| Workflows and package export | Retain distinct Linux, macOS, real consumers, optional Boost and fixture-evaluation lanes; remove duplicate preflight. Exclude repository-only audit records and development configs from distribution. |

## Documentation disposition

| Document group | Decision |
| --- | --- |
| README and CLI reference | Retain distinct orientation and exact command contracts; remove redundant command table. |
| Architecture and architectural rules | Retain native boundaries and actual rules; remove stale mandates for container calls, SDK directories, query write placement and final models. |
| Application, package and monorepo development | Retain topology-specific setup and ownership guidance. |
| Resource ownership | Retain logical-resource model and bounded evidence. |
| Testing and CI | Retain mandatory level 8 policy, native behavioral proof, reconciliation and production no-dev verification. |
| Boost integration and troubleshooting | Retain optional integration, actual dependency blocker and actionable remediation. |
| Getting started, migration guide, runtime components and scaffolding | Delete standalone overlapping pages; preserve necessary guidance in README, canonical bootstrap reference, CLI and testing/CI. |
| Published agent guideline, skill and three references | Retain. Synchronize exact canonical and managed copies, remove obsolete implementation mandates and duplicate prose. |
| Rule coverage registry | Retain actual current references and limitations; remove nonexistent historical specification references and unsupported acceptance claims. |
| Rectification, test-purpose and tooling-purpose registers | Keep as repository-only decision and evidence records, not consumer documentation. |

Checked active relative Markdown links against the Git tree and searched active guidance and selected executable scripts for deleted command references, obsolete PHPStan ownership policy, deleted pages and stale implementation mandates. No remaining active stale references found. Intermediate Pint import cleanup and an accidentally emptied CLI reference were corrected before final executable verification.

## Evidence

- `9cf0a393` mandatory consumer profile and wrapper removal; `113fdc78` document consolidation; `d247fb04` managed guidance and coverage; `246ee328` native diagnostic classification and independent context negative control; `92d6edc1` final fixture/tooling cleanup.
- [Dune CI](https://github.com/AIArmada/dune/actions/runs/48609354708): 226 tests / 1522 assertions, mandatory PHPStan, Pint, Rector, macOS and isolated Composer contexts passed. A real nullable argument fails in both ordinary and independent Laravel contexts; the corrected source passes, permissive consumer config cannot weaken the gate, and missing generic declarations alone do not fail it.
- [Laravel consumer CI](https://github.com/AIArmada/dune/actions/runs/48609354865): native application and package passed, including PostgreSQL 19 and no-dev. Optional Boost failed upstream dependency resolution; no advisory bypass.
- [Evaluation fixture](https://github.com/AIArmada/dune/actions/runs/48609355015) passed; not an independent trial.
- Human consumer documentation: 14 to 10 pages, 64973 to 50218 bytes. Core source: 245394 to 243616 bytes. Test count remains 226; assertions 1507 to 1522. These are size/count observations, not proof of agent performance.
- No downstream repositories changed. Independent source-comment and final architectural acceptance reviews remain PR #21 requirements. Comparative model research ([#11](https://github.com/AIArmada/dune/issues/11)), optional Boost security resolution ([#22](https://github.com/AIArmada/dune/issues/22)) and downstream adoption ([#23](https://github.com/AIArmada/dune/issues/23)) are separate non-blocking follow-ups.

