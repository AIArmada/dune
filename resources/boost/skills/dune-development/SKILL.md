---
name: dune-development
description: Bootstrap and enforce aiarmada/dune Laravel architecture, ownership and testing.
---

## 1. Post-require bootstrap (`vendor/bin/dune`)

After `composer require aiarmada/dune --dev`:
1. Classify (`extra.dune.application` for nested host; `extra.dune.ci="external"` only with custom CI after deleting `.github/workflows/dune.yml`):
   - **App** (`artisan` file): `scaffold:app --apply`; add `App\Platform\PlatformServiceProvider` once in `bootstrap/providers.php`.
   - **Focused pkg**: `scaffold:focused <src> <Name> --apply`.
   - **Modular pkg**: `scaffold:package <src> --apply`; wire `FeatureCatalog::load()`, `ExtensionRegistry`, `FeatureModule` register/boot (no host globals).
2. Move tests to `autoload-dev`. Preview `scaffold:*` before `--apply`; upgrade via `scaffold:sync <src> [--apply]`.
3. Run: `install --dry-run && install`, `rules`, `inventory`, `doctor`.

## 2. Hard invariants

- **Layers**: `Api/` (`final readonly`/interface/enum), `Actions/` (`final readonly`, owns transactions), `Persistence/` (concrete writes), `Models/` (`final`, literal `$table`; no `$touches`/`setTable`/`$this->table=`), `Host/`/`Drivers/` (HTTP/OS/SDK/`Filesystem`/`Process`).
- **Ownership (`feature.json`)**: unique `table:<n>`/`store:<n>` writers (`Actions`/`Persistence`). Unresolved targets, mutating reads, `flush`/`clear`/`flushLocks`, non-migration DDL, pivot creates, unsafe `when`/`unless`/`tap`/`pipe` fail closed.
- **Routes**: `Features/<Name>/Routes/` closure groups (`middleware`, `prefix`, `name`/`as`; array groups need `as`; `withoutMiddleware` keeps valid middleware). `Routes/console.php` uses non-static `Artisan::command`.
- **Hygiene**: zero `AIArmada\Dune\*` runtime imports, suppressions, skips, narrative comments.

## 3. Gate & references

Run `dune format && dune refactor && dune format && dune sync && composer test` (+ `cache:check`, `verify:map`, `verify:run`). See `references/` (`bootstrap-and-conversion.md`, `rules-and-remediation.md`, `verification-and-ci.md`).
