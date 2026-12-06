# Original Dune parity and checker variant audit

Scope: original Laravel Dune app/package architecture and the five embedded generic Dune skills; not the downstream repository's product-specific rule corpus. Audit baseline: Commerce main dfa0c3f3b89ebfd170e1349077e597d4e9755a81. Dune baseline 6a97551a955a8223ed9fde246f204ae3420f8c5ab70035aa5ad3df8adcf8c016.

## Checker variants

The original embedded code has 74 AST checkers (six unique blobs) and 74 ownership rules (eight unique blobs). Inspected a representative of every blob. Counts below are audit-time data, not hardcoded consumer support in executable code.

| AST representative | Blob prefix | Copies | Distinct behavior / disposition |
| --- | --- | ---: | --- |
| addressing | abd344ec9c | 5 | Monorepo autoload lookup; annotation-import/model-resolver carve-outs. Root discovery replaces lookup; no product-specific exemptions. |
| affiliate-network | 49b5d63be1 | 32 | Optional root, shared vendor fallback, restricted Eloquent/HTTP API leaks. Central discovery and stricter framework runtime leak rule. |
| authz | 6726d74ebf | 34 | Root resolution and shared vendor fallback. Central discovery. |
| filament-rewards | 784ce633d2 | 1 | Relative git-diff handling. Ratchet intentionally retired. |
| references | 64f3caf58e | 1 | Strict configuration/source validation, focused models, all Illuminate API leaks, git root-relative ratchet. Central source validation and stronger API shape; no ratchet. |
| shipping | 00c5adf60d | 1 | All Illuminate API leaks and root validation. Covered by generic rule. |

| Ownership representative | Blob prefix | Copies | Distinct behavior / disposition |
| --- | --- | ---: | --- |
| addressing | ab2576d962 | 28 | Configurable root, local catalog, unresolved category fallback. Replace with centralized fail-closed proof. |
| affiliate-network | dc60b24af1 | 27 | Optional constructor root and package default. Central project root. |
| docs | 4efd3caa7d | 2 | Callable handling; central rules reject durable first-class callable capture. |
| events | 664676ceab | 9 | Detect foreign feature model writes from PHPStan receiver types. Central cross-feature API/ownership proof; verify cross-root negatives. |
| filament-events | 86c52de092 | 1 | RateLimiter, Spatie State and Commerce-specific cache/filesystem wrappers; adapter-specific ownership message. Native ecosystem calls require generic review; Commerce wrappers/Filament policy remain downstream. |
| filament-jnt | a511069073 | 2 | Same additional receivers/adapter-specific policy. Preserve downstream checks. |
| filament-membership | a865ce5f38 | 3 | Fail-closed config schema, static self/parent resolution and expanded mutation list. Central discovery, method type analysis and broader mutation list; review saveorignore/updateorinsert. |
| jnt | 7013a45318 | 2 | Extra receivers and type-derived foreign model/state checks. Generic method/receiver review; no downstream hardcoding. |

## Capability disposition

- Preserve feature boundaries, pure immutable API contracts, host/driver isolation, manifest ownership, strict types, explicit routes, action shape and anti-suppression.
- Restore generic scaffolding, lifecycle templates, feature discovery/cache, extension resolution, migration inventory/route comparison and verification journey orchestration through Dune.
- Preserve correction methodology as short on-demand guidance and executable rule registry; no product-specific prose duplicated.
- Intentionally retire broad exceptions, diff ratchets, unresolved resource-category permission and product-specific import carve-outs. Do not weaken strict enforcement to achieve a green downstream run.
- Application runtime Platform templates remain consumer-owned generated source. Dune stays development-only.
- Preserve custom business authorization, tenancy, specific integration receivers, domain rules and CI orchestration in the consumer.
- Remaining evidence: real generated runtime integration, multi-package/nested host fixture, configurable ownership negative controls, distributed CI reconciliation, exact final CI and production no-dev proof.
