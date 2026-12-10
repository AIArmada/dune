# Migration Guide (Hard-Cutover Adoption)

Dune enforces a **clean, single-path architecture**: rather than maintaining legacy compatibility shims, duplicate classes, or `class_alias()` bridges, migrate capabilities incrementally behind clean `feature.json` boundaries and delete superseded code immediately.

---

## Step-by-step adoption plan

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) for the complete sequence and acceptance criteria. This guide expands the existing-project migration steps.

1. **Pin a clean git baseline, require Dune, and snapshot existing routes.**
   Require `aiarmada/dune` strictly in root `require-dev` (never in sub-packages of a monorepo). For nested-host monorepos, set `extra.dune.application` in root `composer.json` **before** capturing route snapshots. Then, in Laravel applications, record the exact route table before refactoring so you can verify zero accidental route drift afterward:
   ```sh
   composer config repositories.dune vcs https://github.com/AIArmada/dune
   composer require aiarmada/dune:dev-main --dev
   vendor/bin/dune routes:snapshot > /tmp/routes-before.json
   ```

2. **Normalize Composer autoloading and install Dune.**
   - Move test namespaces (`Tests\*`) into `autoload-dev`, move helpers into scanned PSR-4 roots, and set `extra.dune.application` / `extra.dune.ci` if converting a monorepo.
   - Preview and run installer:
     ```sh
     vendor/bin/dune install --dry-run
     vendor/bin/dune install
     ```

   Read the published `dune-development` skill and all references; run `vendor/bin/dune rules`, `vendor/bin/dune inventory` and `vendor/bin/dune doctor` before scaffolding.

3. **Scaffold `Platform/` and create feature manifests first.**
   Manifest errors (`manifest`, duplicate ownership) block clean AST and PHPStan checks, so stabilize `feature.json` definitions early:
   - Fix any duplicate `table:*` or `store:*` ownership claims across features/packages.
   - Ensure every listed writer is a concrete class in `Actions/` or `Persistence/`, or an explicitly declared final model satisfying the [native lifecycle proof](resource-ownership.md#native-lifecycle) for its own tables.
   - Register only `App\Platform\PlatformServiceProvider` in `bootstrap/providers.php` (apps) or wire `FeatureCatalog::load()` cleanly (modular packages).

4. **Resolve static diagnostics by root cause, one capability at a time.**
   - Establish an explicit public `Api/` for cross-feature callers; preserve native Laravel types and existing contracts.
   - Extract external SDKs, HTTP clients, `Filesystem`, and `Process` calls into `Host/` (or package `Host/`/`Drivers/`) behind contracts in `Shared/Contracts/` or `Contracts/`.
   - Keep native transaction placement and preserve connection semantics; move general durable mutations into `Actions/` and `Persistence/` only when required by the existing ownership gate; retain only proven native model lifecycle invariants, eliminate model `$touches` and unsafe table overrides. Preserve contracts and tests. Apply the [source comment review](../resources/boost/skills/dune-development/references/rules-and-remediation.md#source-comment-review) to the migration diff.
   - Wrap feature HTTP routes inside same-file closure groups in `Features/<Name>/Routes/*.php` (and use non-static `Artisan::command` closures in `Routes/console.php`).

5. **Synchronize agent context atomically.**
   Replace legacy generic architecture prompts cleanly with Dune's published guidelines (`AGENTS.md`, plus `CLAUDE.md` when configured) and `dune-development` skill—`vendor/bin/dune install` and `sync` publish these natively without requiring Laravel Boost, while Boost users can additionally run `php artisan boost:install --guidelines --skills --no-interaction` followed by `vendor/bin/dune sync && vendor/bin/dune doctor` to preserve product-specific instructions cleanly.

6. **Verify full parity and production `--no-dev` boot.**
   ```sh
   vendor/bin/dune routes:snapshot > /tmp/routes-after.json
   vendor/bin/dune routes:compare /tmp/routes-before.json /tmp/routes-after.json
   vendor/bin/dune format
   vendor/bin/dune refactor
   vendor/bin/dune format
   vendor/bin/dune sync
   vendor/bin/dune doctor
   composer ci
   ```
   Complete applicable verification maps and journeys; do not treat route parity alone as behavioral proof. Finally, verify a clean checkout installs cleanly without dev dependencies (`composer install --no-dev --optimize-autoloader --classmap-authoritative`) and boots cleanly with `php artisan platform:cache`.

7. **Report generic framework defects cleanly.**
   If you hit a genuine false positive on valid Laravel/PHP patterns, isolate a minimal positive and negative reproduction against the current commit instead of adding project-specific waivers or suppressions.

---

## Setting up a verification journey (`verify/harness.json`)

For critical end-to-end flows, create a disposable consumer harness in `verify/harness.json` (`schema: 1`) paired with documentation in `verify/feature-map/<feature>.md`:

```json
{
  "schema": 1,
  "journeys": {
    "checkout": {
      "launch": ["php", "verify/launch.php"],
      "doctor": ["php", "verify/doctor.php"],
      "drive": ["php", "verify/drive.php"],
      "evidence": ["php", "verify/evidence.php"],
      "cleanup": ["php", "verify/cleanup.php"],
      "artifacts": ["verify/evidence/checkout/result.json"]
    }
  }
}
```

- Every script array is consumer-provided and executed directly (never shell-interpolated).
- Target disposable services/ports; write concrete request + independent persistence evidence to `verify/evidence/<journey>/`, keeping secrets out of output artifacts.
- Preview with `vendor/bin/dune verify:run checkout --dry-run` before running; Dune executes `cleanup` even on failures and verifies artifacts survive cleanup untouched.
- Required sections for `verify/feature-map/*.md` are enforced by `VerificationMap` (`vendor/bin/dune verify:map`).
