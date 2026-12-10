---
name: dune-development
description: Bootstrap and enforce aiarmada/dune Laravel architecture, ownership and testing.
---

## 1. Post-require bootstrap (`vendor/bin/dune`)

Read [adoption protocol](references/bootstrap-and-conversion.md) in full.
1. Classify app, focused/modular package or monorepo; normalize config; snapshot routes before conversion.
2. Run `install --dry-run`, then `install`. Read references; run `rules`, `inventory`, `doctor`. Sync and doctor after Boost.
3. Preview/apply `scaffold:app`, `scaffold:focused <src> <Name>` or `scaffold:package <src>`; wire providers and manifests.
4. Hard cutover; delete superseded code; fix violations, add tests. On upgrades sync resources/templates.

## 2. Agent-first decision rule

One canonical path; explicit ownership and fail-closed proof. Preserve behavior; follow `rules-and-remediation.md`. Run `diagnose --json` and `explain <diagnostic-id>`; honor remediation and preservation requirements. Filters never hide failures; blocked checks require repair.

## 3. Hard invariants

- **Layers**: `Api/` (public contracts, including native Laravel types), `Actions/` (use-cases, transactions), `Persistence/` (writes), `Models/` (final, literal table; declared lifecycle; no touches/retargeting), `Host/`/`Drivers/` (external I/O).
- **Ownership**: unique `table:<n>`/`store:<n>` writers in `feature.json`; unresolved targets, mutating reads, unsafe callbacks and non-migration DDL fail closed.
- **Routes**: explicit closure groups with middleware, prefix and name/as; non-static `Artisan::command` in `Routes/console.php`.
- **Hygiene**: no runtime Dune imports, suppressions, skips, legacy or backfills. Preserve useful explanatory comments and PHPDoc.

## 4. Gate & references

Run `vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format && vendor/bin/dune sync && vendor/bin/dune doctor && composer ci`. Complete route comparison, maps/journeys and no-dev proof as applicable. Report unverified gates. References: `bootstrap-and-conversion.md`, `rules-and-remediation.md`, `verification-and-ci.md`.
