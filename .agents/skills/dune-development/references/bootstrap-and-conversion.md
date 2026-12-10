# Agent Bootstrap and Conversion Protocol

This is the canonical post-require adoption protocol for human developers and coding agents. Execute it immediately after adding `aiarmada/dune` to root `require-dev`, before implementing features or declaring adoption complete.

**First discovery:** Composer require alone does not install Dune configuration or publish agent instructions. With the default Composer vendor directory, read `vendor/aiarmada/dune/resources/boost/skills/dune-development/SKILL.md` and this bundled reference directly. When working on Dune itself, use the corresponding `resources/boost/` source files. After installation, use the published `.agents/skills/dune-development/` copies (or your configured agent destination). No Laravel Boost, Composer post-install hook, or bootable Artisan app is required for native publishing.

## Required sequence

1. Classify the repository and normalize its Composer, CI and test layout (sections 1–2). For an existing project, record a clean Git baseline and, for a Laravel host, capture the existing route snapshot before changing runtime code (section 5).
2. Preview and execute Dune installation, then read the published skill and its references; inspect rules, inventory and doctor (section 3).
3. Preview and apply the applicable runtime scaffolds, wire their providers and create manifests (section 4). For existing repositories, migrate capabilities and delete superseded implementations (section 5).
4. Fix all ownership and architecture diagnostics at their root cause; never introduce suppressions, duplicate runtime paths, backfills or compatibility shims. Add meaningful tests and applicable verification maps and journeys.
5. Run the full completion gate (section 6), verify production without development dependencies, and commit the generated resources with the implementation. Do not stop at successful installation, a passing static check or `composer test` alone.

For updates to an already adopted project, read the updated bundled skill, preview and run `vendor/bin/dune sync`, preview/apply applicable `scaffold:sync` changes, resolve new diagnostics, and run the same completion gate. Do not reinstall duplicate agents or keep obsolete templates.

## 1. Repository classification matrix

| Signal | Repo type | Managed `composer.json` location | Scaffold strategy | CI template |
| --- | --- | --- | --- | --- |
| Root `artisan` regular PHP file | Laravel application | Root | `scaffold:app`, `scaffold:feature app <Name>` | PostgreSQL 19 + `APP_KEY` + `cache:check` |
| No `artisan`, or `artisan` symlink -> `vendor/bin/testbench` (non-modular) | Focused package | Package root | `scaffold:focused <src> <Name>` | PostgreSQL 19 only if `orchestra/testbench` installed |
| Modular package (multiple capabilities / features) | Modular package | Package root | `scaffold:package <src>`, `scaffold:feature <src> <Name>` | PostgreSQL 19 only if `orchestra/testbench` installed |
| Root Composer + `packages/*/composer.json` (plus optional `extra.dune.application`) | Composer monorepo | Root only | `scaffold:package <pkg-src>`, optional `scaffold:app` in nested app | Default generated or `extra.dune.ci="external"` |

Never install Dune inside sub-packages of a monorepo; install once at the root. Never replace a Testbench symlink with a fake `artisan` file.

## 2. Pre-install `composer.json` and layout checks

Before running `vendor/bin/dune install`:
1. Check `autoload.psr-4`:
   - Every namespace prefix MUST end with `\\` (canonical escaped `\\` in JSON).
   - No overlapping source directories; no duplicate namespaces across paths.
   - Move any test namespaces (`Tests\`, `*\Tests\`, paths under `tests/`) from `autoload` to `autoload-dev`.
   - Keep `autoload.files` inside scanned PSR-4 source roots. Keep `autoload.classmap` inside scanned PSR-4 roots and free of non-`.php` executable extensions (`.inc`, `.hh`, etc.) and `.blade.php`.
   - Only canonical database mappings belong under `Database\Factories\` -> `database/factories/` and `Database\Seeders\` -> `database/seeders/`.
2. Check symlinks: Dune fails closed if any PSR-4 root, auxiliary path, manifest, source file, or `.dune/*` config is a symlink.
3. Monorepo nested Laravel host (optional):
   ```json
   {
     "extra": {
       "dune": {
         "application": "demo",
         "ci": "external"
       }
     }
   }
   ```
   - `extra.dune.application` directory must contain its own `composer.json` (with its own PSR-4 mappings) and real `artisan` file. Include its tests in root `phpunit.xml`.
   - Set `"ci": "external"` ONLY if the repository keeps custom CI workflows; remove any `.github/workflows/dune.yml` before running `install` or `sync`.
4. PHPUnit configuration (`phpunit.xml` or `phpunit.xml.dist`):
   - Remove `defaultTestSuite` and `<groups>` filters.
   - For Laravel / Testbench CI: do not set `DB_CONNECTION` other than `pgsql`, nonempty `DB_URL`, or `server`/forced `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` conflicting with disposable CI values (`127.0.0.1`/`localhost`, `5432`, `dune`, `dune-test`). `DB_DATABASE` must be consistent and safe (never `postgres`, `template0`, `template1`).
5. Optional CI preparation hook: add `"dune:prepare": "..."` to root `composer.json` `scripts` if services/extensions need setup after `composer install` and before `doctor`/`ci`. Receives `DUNE_POSTGRES_CONTAINER` in generated PostgreSQL CI.

## 3. Initial setup sequence & agent resource sync

Run in order, after configuration normalization and any pre-conversion route snapshot:
```sh
vendor/bin/dune install --dry-run
vendor/bin/dune install
```
Read the published `.agents/skills/dune-development/SKILL.md` and all three references before making runtime changes.
Native agent-resource publishing runs automatically inside `install` / `sync`:
- Always manages `<!-- dune:guidelines:start -->` ... `<!-- dune:guidelines:end -->` in `AGENTS.md` and `.agents/skills/dune-development/` (`SKILL.md` + `references/*.md`), preserving consumer text and unrelated skills.
- Optional `extra.dune.agents` in root `composer.json` (array of `"claude_code"`, `"cursor"`, `"copilot"`) or supported agents in `boost.json` adds `CLAUDE.md`, `.claude/skills/`, `.cursor/skills/`, `.github/skills/`. Deselecting removes obsolete Dune blocks/directories without deleting consumer instructions.
- Never place unowned files or symlinks inside selected/reserved `dune-development/` or `references/` paths (`doctor`/`sync`/`ci` fail closed).

Then inspect:
```sh
vendor/bin/dune rules
vendor/bin/dune inventory
vendor/bin/dune doctor
```
If optional `laravel/boost` is installed in a Laravel app, publish Boost assets with default destinations and immediately reconcile with Dune (never customize Boost paths for Dune resources; delete stale manual generic copies):
```sh
APP_ENV=local APP_DEBUG=true php artisan boost:install --guidelines --skills --no-interaction
vendor/bin/dune sync
vendor/bin/dune doctor
```

## 4. Scaffolding and wiring runtime components

Always preview without `--apply` first, inspect collisions, then apply:
- **Laravel application**:
  1. `vendor/bin/dune scaffold:app --apply`
  2. Add `App\Platform\PlatformServiceProvider::class` once in `bootstrap/providers.php`. Never manually list `App\Features\*\FeatureServiceProvider` in `bootstrap/providers.php`.
  3. Create features: `vendor/bin/dune scaffold:feature app <PascalCaseName> --apply`.
  4. Reformat scaffold output if package tooling ran before editing: `vendor/bin/dune format`.
- **Focused package** (non-modular):
  1. `vendor/bin/dune scaffold:focused <source-root> <ProviderPrefix> --apply`.
  2. Expose provider via Composer `extra.laravel.providers` if auto-discovered.
- **Modular package**:
  1. `vendor/bin/dune scaffold:package <source-root> --apply`.
  2. In the package service provider:
     - Load catalog via `FeatureCatalog::load($packageRoot, '<PackageRootNamespace>', '<source-dir>')` using the package's root PSR-4 namespace (pass `__NAMESPACE__` only if the provider lives directly at that root namespace rather than under `Providers\`; 3rd parameter defaults to `'src'`, or e.g. `'lib'`).
     - Bind `ExtensionRegistry` with `$catalog['extensions']`.
     - Validate every `Features\<Name>\FeatureModule` implements `<PkgNamespace>\Platform\FeatureModule` before `register($this->app)` and `boot($this->app)`.
     - Do not import host application classes. Verify any host-wide configuration effects through consumer tests.
- **Synchronizing Platform templates after Dune updates**:
  ```sh
  vendor/bin/dune scaffold:sync <source-root>
  vendor/bin/dune scaffold:sync <source-root> --apply
  vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format
  vendor/bin/dune sync && vendor/bin/dune doctor
  composer ci
  ```
  `scaffold:sync` replaces ONLY canonical `Platform/` template files (`FeatureCatalog`, `CatalogScanner`, `ExtensionRegistry`, `FeatureModule`, `PlatformServiceProvider`, `CacheCommand`, `ClearCommand`), leaving `feature.json`, `FeatureServiceProvider`/`FeatureModule`, and `bootstrap/providers.php` untouched.

## 5. Hard-cutover migration procedure (existing projects)

Do NOT create compatibility shims, legacy aliases, or dual code paths:
1. Pin git baseline, require `aiarmada/dune` in root `--dev` (configuring `extra.dune.application` first in nested-host monorepos), and snapshot current routes (`Laravel` app):
   ```sh
   composer config repositories.dune vcs https://github.com/AIArmada/dune
   composer require aiarmada/dune:dev-main --dev
   vendor/bin/dune routes:snapshot > /tmp/routes-before.json
   ```
2. Complete sections 1–3 in order, then scaffold and wire runtime components as specified in section 4.
3. Create/fix `feature.json` manifests first (catalog errors block PHPStan and AST checks): fix duplicate resource claims, non-concrete or invalid Action/Persistence/native lifecycle model writers, unknown top-level keys, and duplicate JSON keys.
4. Migrate one capability at a time:
   - Establish the owning feature's public `Api/` or declare exact feature-relative PHP class files in `exports`; preserve native Laravel contracts. Public access does not authorize foreign writes.
   - Keep native external I/O and dependency injection in their appropriate existing locations; enforce proven feature boundaries, not directory-based SDK restrictions.
   - Move general DB/Store/Cache writes into `Actions/` or `Persistence/`, preserve native transaction placement, connection identity and rollback; use declared final native model lifecycle only for required native save/delete invariants, do not remove native model overrides or guards to satisfy static syntax policy. The current write proof limitations remain pending rectification.
   - Preserve native HTTP and console registration and authorization; use runtime route comparison and consumer tests.
   - Delete superseded legacy classes/files and obsolete generic guidelines immediately.
5. Verify parity and clean no-dev runtime:
   ```sh
   vendor/bin/dune routes:snapshot > /tmp/routes-after.json
   vendor/bin/dune routes:compare /tmp/routes-before.json /tmp/routes-after.json
   vendor/bin/dune cache:check
   ```
   Complete the full gate in section 6 before final handoff.

## 6. Mandatory completion gate

From the consumer repository root, with the project's disposable test services configured, run:

```sh
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune sync
vendor/bin/dune doctor
composer ci
```

`composer ci` runs the mandatory static and full strict test gates and Laravel cache parity where applicable. `composer test` is useful during development, but is not the complete adoption gate. For external distributed CI, also require all shard receipts to reconcile against the full discovered inventory. Run applicable `verify:map` and `verify:run <journey>` checks and compare pre/post migration route snapshots where a Laravel host exists. Route parity alone is not behavioral proof.

Verify a clean, isolated production installation with `composer install --no-dev --optimize-autoloader --classmap-authoritative` and exercise the application's boot/cache commands or the package's relevant consumer integration; Dune must not be required at runtime. Review and commit generated configuration, Composer scripts, agent resources, runtime templates, feature manifests and tests. Report actual command results and any unverified gates; do not claim completion on skipped, failed, incomplete or unexecuted verification.
