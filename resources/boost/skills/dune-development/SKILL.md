---
name: dune-development
description: Bootstrap and enforce aiarmada/dune Laravel architecture, ownership and testing.
---

## 1. Post-require bootstrap (`vendor/bin/dune`)

Read [canonical adoption protocol](references/bootstrap-and-conversion.md) in full. Composer require alone does not publish context.
1. Classify app, focused/modular package or monorepo; normalize Composer/test/CI config; snapshot existing Laravel routes before conversion.
2. Run `install --dry-run` then `install`. Read published skill/references; run `rules`, `inventory`, `doctor`. Sync and doctor after optional Boost.
3. Preview/apply `scaffold:app`, `scaffold:focused <src> <Name>` or `scaffold:package <src>` as applicable; wire providers and manifests per reference.
4. Migrate by hard cutover; delete superseded code; fix violations and add tests. On upgrades, sync resources and platform templates.

## 2. Agent-first decision rule

Minimize architectural ambiguity, not maximize rigidity. Use one canonical implementation path per responsibility, explicit ownership and fail-closed proof. Laravel supplies the runtime; Dune supplies deterministic architecture. Prefer native Laravel mechanisms within the active rules. Do not introduce opaque callbacks, duplicate implementations, artificial wrappers, or weaken business invariants just to satisfy a diagnostic. If the active rules conflict with a required behavior, record the concrete reproduction, rule ID and safety invariant; retain enforcement and seek a canonical design decision rather than bypass it.

## 3. Hard invariants

- **Layers**: `Api/` (immutable), `Actions/` (final readonly, transactions), `Persistence/` (writes), `Models/` (final, literal table; no touches/retargeting), `Host/`/`Drivers/` (external I/O).
- **Ownership**: unique `table:<n>`/`store:<n>` writers in `feature.json`; unresolved targets, mutating reads, unsafe callbacks and non-migration DDL fail closed.
- **Routes**: explicit closure groups with middleware, prefix and name/as; non-static `Artisan::command` in `Routes/console.php`.
- **Hygiene**: no runtime Dune imports, suppressions, skips, legacy, backfills or narrative comments.

## 4. Gate & references

Run `vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format && vendor/bin/dune sync && vendor/bin/dune doctor && composer ci`. Complete applicable route comparison, verification maps/journeys and clean no-dev runtime proof. Report unverified gates. See `references/`: `bootstrap-and-conversion.md`, `rules-and-remediation.md`, `verification-and-ci.md`.
