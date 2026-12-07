# Agent Bootstrap and Conversion Protocol

Execute this procedure immediately after adding `aiarmada/dune` to `require-dev`.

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

Run in order:
```sh
vendor/bin/dune install --dry-run
vendor/bin/dune install
```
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
     - Never import `App\*` or mutate host globals (`Model::unguard`, `Model::shouldBeStrict`, `Date::use`, etc.).
- **Synchronizing Platform templates after Dune updates**:
  ```sh
  vendor/bin/dune scaffold:sync <source-root>
  vendor/bin/dune scaffold:sync <source-root> --apply
  vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format
  vendor/bin/dune check && composer test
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
2. Fix `composer.json` autoload/test separation and run `vendor/bin/dune install --dry-run && vendor/bin/dune install`.
3. Create/fix `feature.json` manifests first (catalog errors block PHPStan and AST checks): fix duplicate resource claims, non-concrete or non-Action/Persistence writers, unknown top-level keys, and duplicate JSON keys.
4. Migrate one capability at a time:
   - Extract immutable `Api/` DTOs and contracts for cross-feature callers.
   - Move external HTTP/OS/SDK/`Filesystem`/`Process` calls into `Host/` (or package `Host/`/`Drivers/`) behind contracts.
   - Move DB/Store/Cache writes into `Actions/` or `Persistence/`, wrap multi-step transactions in `Actions/`, remove `Models/` overrides (`getTable` in app, `setTable`, `$touches`, `$this->table = ...`, `$guarded = []`).
   - Wrap HTTP routes in explicit closure groups inside `Features/<Name>/Routes/*.php`; place Artisan commands/schedules in `Routes/console.php`.
   - Delete superseded legacy classes/files and obsolete generic guidelines immediately.
5. Verify parity and clean no-dev runtime:
   ```sh
   vendor/bin/dune routes:snapshot > /tmp/routes-after.json
   vendor/bin/dune routes:compare /tmp/routes-before.json /tmp/routes-after.json
   vendor/bin/dune cache:check
   composer ci
   ```
   Test production `--no-dev` boot in an isolated/clean checkout (`composer install --no-dev --optimize-autoloader --classmap-authoritative`) before final handoff.
