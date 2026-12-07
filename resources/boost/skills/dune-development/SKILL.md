---
name: dune-development
description: Bootstrap and enforce aiarmada/dune Laravel architecture, ownership and testing.
---

## 1. Post-require bootstrap (`vendor/bin/dune`)

After adding `aiarmada/dune` to root `require-dev`, do not assume Composer published agent context. Read [the canonical bootstrap and conversion protocol](references/bootstrap-and-conversion.md) in full and execute its required sequence:

1. Classify the repository (app, focused package, modular package or monorepo), normalize Composer/test/CI configuration, and capture the existing Laravel route baseline before runtime conversion.
2. Run `vendor/bin/dune install --dry-run` then `vendor/bin/dune install`. Load the published skill and references; inspect `rules`, `inventory`, `doctor`. If Boost is installed, publish its assets then sync and run doctor.
3. Preview and apply applicable scaffolding: `scaffold:app` (register the platform provider once), `scaffold:focused <src> <Name>`, or `scaffold:package <src>` (wire the catalog and feature modules). Add features and manifests. Follow the reference for exact wiring.
4. Migrate existing capabilities by hard cutover, remove superseded code, fix violations, add tests and run the full completion gate. Installation alone is not adoption.

On upgrades, read the updated bundled protocol, sync managed resources and applicable platform templates, then run the same completion gate.

## 2. Hard invariants

- **Layers**: `Api/` (`final readonly`/interface/enum), `Actions/` (`final readonly`, owns transactions), `Persistence/` (writes), `Models/` (`final`, literal `$table`; no `$touches`/`setTable`/`$this->table=`), `Host/`/`Drivers/` (HTTP/OS/SDK/`Filesystem`/`Process`).
- **Ownership (`feature.json`)**: unique `table:<n>`/`store:<n>` writers (`Actions`/`Persistence`). Unresolved targets, mutating reads, `flush`/`clear`/`flushLocks`, non-migration DDL, pivot creates, unsafe `when`/`unless`/`tap`/`pipe` fail closed.
- **Routes**: `Features/<Name>/Routes/` closure groups (`middleware`, `prefix`, `name`/`as`; array groups need `as`; `withoutMiddleware` keeps valid middleware). `Routes/console.php` uses non-static `Artisan::command`.
- **Hygiene**: zero `AIArmada\Dune\*` runtime imports, suppressions, skips, narrative comments.

## 3. Gate & references

Run `vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format && vendor/bin/dune sync && vendor/bin/dune doctor && composer ci`. Complete applicable route comparison, verification maps/journeys and clean `--no-dev` runtime checks. Never stop at `composer test` alone for adoption. See `references/`: `bootstrap-and-conversion.md` (authoritative sequence and completion gate), `rules-and-remediation.md`, `verification-and-ci.md`.
