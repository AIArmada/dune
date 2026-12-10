---
name: dune-development
description: Bootstrap and enforce aiarmada/dune Laravel architecture, ownership and testing.
---

## 1. Post-require bootstrap (`vendor/bin/dune`)

Read [adoption protocol](references/bootstrap-and-conversion.md) in full. Composer require alone does not publish context.
1. Classify app, focused/modular package or monorepo; normalize Composer/test/CI config; snapshot existing Laravel routes before conversion.
2. Run `install --dry-run` then `install`. Read skill/references; run `rules`, `inventory`, `doctor`. Sync and doctor after optional Boost.
3. Preview/apply `scaffold:app`, `scaffold:focused <src> <Name>` or `scaffold:package <src>` as applicable; wire providers and manifests per reference.
4. Migrate by hard cutover; delete superseded code; fix violations and add tests. On upgrades, sync resources/templates.

## 2. Agent-first decision rule

One canonical path; explicit ownership and fail-closed proof. Preserve behavior; follow `rules-and-remediation.md` when rules conflict.


Use `vendor/bin/dune diagnose --json` for current structured findings and `vendor/bin/dune explain <diagnostic-id>` for an exact finding. Use `--feature=<name>` or `--rule=<id>` only to select output; unselected findings still fail the command. Follow the reported remediation and preservation requirements, never invent ownership, and resolve blocked checks before claiming conformance. Diagnostics are not a substitute for the full CI gate.

## 3. Hard invariants

- **Layers**: `Api/` (immutable), `Actions/` (final readonly, transactions), `Persistence/` (writes), `Models/` (final, literal table; declared lifecycle; no touches/retargeting), `Host/`/`Drivers/` (external I/O).
- **Ownership**: unique `table:<n>`/`store:<n>` writers in `feature.json`; unresolved targets, mutating reads, unsafe callbacks and non-migration DDL fail closed.
- **Routes**: explicit closure groups with middleware, prefix and name/as; non-static `Artisan::command` in `Routes/console.php`.
- **Hygiene**: no runtime Dune imports, suppressions, skips, legacy, backfills or narrative comments.

## 4. Gate & references

Run `vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format && vendor/bin/dune sync && vendor/bin/dune doctor && composer ci`. Complete route comparison, maps/journeys and no-dev proof as applicable. Report unverified gates. References: `bootstrap-and-conversion.md`, `rules-and-remediation.md`, `verification-and-ci.md`.
