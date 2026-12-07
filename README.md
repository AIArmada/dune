# Dune

Development-only Laravel Dune governance and native agent resources with optional Boost integration. Baseline: PHP 8.5, Pest 5.3.7+, PHPStan 2.3 at level 8, Pint, Rector and PostgreSQL 19 for generated Laravel CI. Canonical runtime scaffolding templates are generated into consumer source; no runtime dependency or auto-discovered service provider is shipped.

## Documentation

- [Getting started](docs/getting-started.md)
- [Architecture](docs/architecture.md)
- [Architectural rules](docs/architectural-rules.md)
- [Application development](docs/application-development.md)
- [Package development](docs/package-development.md)
- [Monorepo development](docs/monorepo-development.md)
- [Resource ownership](docs/resource-ownership.md)
- [Runtime components](docs/runtime-components.md)
- [Scaffolding](docs/scaffolding.md)
- [Testing and ci](docs/testing-and-ci.md)
- [Boost integration](docs/boost-integration.md)
- [Migration guide](docs/migration-guide.md)
- [Cli reference](docs/cli-reference.md)
- [Troubleshooting](docs/troubleshooting.md)

## Install

```sh
composer config repositories.dune vcs https://github.com/AIArmada/dune
composer require aiarmada/dune:dev-main --dev
vendor/bin/dune install --dry-run
vendor/bin/dune install
composer test
```

Use the main development branch until a release is tagged. The installer publishes Dune guidance to AGENTS.md and .agents/skills without Boost. See [agent guidance and Boost integration](docs/boost-integration.md) for additional agents and optional Boost publishing. Review and commit the managed files and configure the `dune` job as a required check. Use `vendor/bin/dune sync --dry-run` and `vendor/bin/dune sync` after source-layout or dependency changes; do not edit managed files directly. The installer preserves custom Composer test/CI steps after mandatory gates, deduplicates equivalent unfiltered test runners, and retains filtered runs and project-specific wrappers. Other project-specific PHPStan/Rector checks can run separately.

## Commands

| Command (after `vendor/bin/dune`) | Purpose |
| --- | --- |
| `doctor` | Verify managed configuration and scripts |
| `check` / `architecture` / `analyse` | Run mandatory checks or individual architecture/PHPStan checks |
| `lint` / `format` / `refactor` | Verify or apply tooling |
| `tests` / `ci` | Strict full-suite execution / complete CI and Laravel cache parity |
| `ci:prepare` | Run the optional project-owned CI setup hook |
| `inventory` / `rules` / `coverage` | Discover ownership, rule identifiers and enforcement evidence |
| `verify:map` / `verify:run <journey>` | Validate feature-map structure / execute declared verification journey |
| `tests:discover` / `tests:shard` / `tests:reconcile` | Capture full test inventory, execute shards and reconcile distributed reports |
| `scaffold:app` / `scaffold:package` / `scaffold:focused` / `scaffold:feature` / `scaffold:sync` | Preview or apply canonical consumer source generation |
| `routes:snapshot` / `routes:compare before.json after.json` | Verify route identity across conversions |
| `cache:check` | Verify isolated cached and uncached route identity |

Composer aliases `dune:<command>` are installed for `check`, `tests`, `ci`, `ci:prepare`, `architecture`, `analyse`, `lint`, `format`, `refactor`, `doctor`, `sync`, `inventory`, `rules`, `coverage`, `verify:map`, `cache:check`, `routes:snapshot` and `routes:compare`. Invoke `scaffold:*`, `verify:run` and `tests:discover` / `tests:shard` / `tests:reconcile` directly via `vendor/bin/dune`. Project-owned aliases such as `arch:check` remain untouched. Run cache verification only in development or CI, with required services available and no existing platform cache.

## Consumer configuration

- For consumer-owned CI, set `extra.dune.ci` to `external` in Composer. Remove any generated `.github/workflows/dune.yml` before switching. Dune still manages the mandatory local gates and tool configuration; the consumer is responsible for invoking them in its own workflow. A canonical `artisan` symlink to `vendor/bin/testbench` is recognized as a package entrypoint, not a Laravel application.

- A Composer monorepo may explicitly declare one separate Laravel host with `extra.dune.application` (a top-level directory containing its own Composer manifest and a real Artisan entrypoint). Dune scans its production and auxiliary sources alongside local packages. The consumer must install host dependencies, include host tests in its selected root test suite, and orchestrate host services. Root PSR-4 and local `packages/*/composer.json` roots must be unambiguous. Move test-directory mappings to `autoload-dev`; Dune reports all misplaced PSR-4 test mappings together. Canonical database factories and seeders are scanned as auxiliary files. Production helper/classmap entries must live in scanned source roots.
- Generated Laravel and Testbench CI uses PostgreSQL 19 with disposable local credentials, the actual server-version assertion, and a database named by the active PHPUnit configuration's consistent safe `DB_DATABASE` declaration (default `dune`). Explicit non-PostgreSQL drivers, nonempty DB_URL and forced host, port or credential overrides incompatible with the disposable service are rejected. Unforced credential defaults may remain for local development. Laravel CI generates an ephemeral application key; define a project-owned Composer `dune:prepare` script for additional CI setup after dependencies are installed and before the mandatory doctor/check/test gates. The script receives `DUNE_POSTGRES_CONTAINER` in generated PostgreSQL CI. Other service containers and credentials remain project responsibilities.
- Pest discovery requires every conventional `*Test.php` in root/package tests directories to be selected. PHPUnit default-suite/group restrictions and recognizable Pest focus/skip declarations are rejected. Test impact analysis is explicitly disabled for discovery and execution. Successful serial and parallel runs must reconcile their JUnit test identities and dataset counts against loaded and discovered tests using Pest's reporting metadata, in addition to the conventional-file inventory. Serial execution is default; opt into automatic Pest worker allocation with `DUNE_TEST_PROCESSES=auto composer test`, or select 1–32 workers with `DUNE_TEST_PROCESSES=4 composer test`. Set the repository Actions variable `DUNE_TEST_PROCESSES` to `auto` or an explicit count to opt in for generated CI. Isolate worker database and other state before enabling parallel execution. Composer's process timeout is disabled only for managed test/CI entrypoints.
- Bootstrap cache files are excluded from source checks, Pint and Rector. Larastan is included explicitly unless actually registered by the PHPStan extension installer. Canonical project/package `config` and manifest-backed feature `Config` directories are discovered for Larastan. The same directories may use `env()`; arbitrary consumer PHPStan configuration and extensions are not merged into the mandatory configuration.

For distributed CI, run `vendor/bin/dune tests:discover <new-directory>` in a full discovery job and publish both evidence files. Download the discovery artifacts into each shard job, run `vendor/bin/dune tests:shard <discovery-directory> <index/total> <new-directory>` and publish the JUnit report and receipt. Choose a shard count that leaves no shard empty. The wrapper preserves Dune's strict Pest flags and worker configuration, records the process exit and binds the report to discovery with SHA-256 digests. Require every shard's successful exit in CI, then run `vendor/bin/dune tests:reconcile <discovery-directory> <shard-directory>...` on the full receipt set at the same revision and equivalent project path. Reconciliation rejects missing/duplicate shards, failed exits, altered reports and missing, duplicate, skipped or unexpected test identities. CI remains responsible for trusted artifacts and the same source revision; hashes are integrity checks, not authentication.

## Runtime scaffolding

Preview `vendor/bin/dune scaffold:app`, `vendor/bin/dune scaffold:package src` or `vendor/bin/dune scaffold:feature app Orders`; repeat with `--apply` to create files. Use the actual PSR-4 source path for a package in a monorepo. Register the generated application PlatformServiceProvider once in bootstrap/providers.php. Package service providers must register and boot their discovered modules; generated package Platform files have no host-global mutations. For a focused package without modular features, preview `vendor/bin/dune scaffold:focused src Quotes`, apply and register its generated provider through Composer package discovery if needed. The initial scaffolder refuses conflicting existing files. To adopt a newer canonical Platform implementation, preview `vendor/bin/dune scaffold:sync <source-root>`; review the listed canonical paths, then explicitly apply with `--apply`, run formatting/refactoring and all quality gates, and commit the reviewed changes. Synchronization replaces only the known Platform template files, never feature manifests, feature modules, consumer provider registrations or arbitrary files. Do not independently maintain generic Platform implementations. Catalog feature paths are relative to the production source root (for example, `Features/Orders`), including in the generated platform cache. Runtime templates are consumer-owned generated files and have no dependency on Dune's dev tooling. Build production artifacts from a clean checkout without development-generated Laravel package/service caches.

## Runtime journey verification

Define `verify/harness.json` with schema 1 and a `journeys` object. Each journey names five commands as literal argv arrays (`launch`, `doctor`, `drive`, `evidence`, `cleanup`) and nonempty `artifacts` paths under `verify/evidence/<journey>/`. Commands and business assertions belong to the consumer. Use an isolated disposable database and port; cleanup must stop only resources launched by the journey. Do not put secrets in evidence.

Preview with `vendor/bin/dune verify:run <journey> --dry-run`; execute without the flag. Dune runs the ordered commands, invokes cleanup on success or failure, rejects stale/missing/empty artifacts, and verifies that evidence survives cleanup unchanged. Capture an action, its observed result, and an independent persistence check. The runner verifies orchestration and artifact integrity, not the semantic truth of consumer assertions.

## Enforcement and evidence

Use `vendor/bin/dune coverage` for the machine-readable requirement registry, including rule identifiers, tests, enforcement status and limitations. The registry replaces duplicative narrative rule descriptions. Source checks cover feature isolation, public APIs, adapters, manifests, resource ownership, transactions, migrations, route groups, strict types and common footguns. Explicit closure-based route groups must be in the same file as their HTTP routes; attributes must not be literal empty or invalid values. Dynamic values still require runtime verification. Static analysis is conservative: unresolved modular write targets fail closed (including pivot mutations and variable-assigned plain query builders). Declare and write the actual pivot table through an explicit model with a literal protected table or a chained literal `DB::table()` target in its declared writer. For conditional writes, use a model-typed Eloquent `Model::query()` builder or a chained literal `DB::table(...)->when(...)->update(...)` target without retargeting. Model-based write inference requires Laravel's effective getTable/setTable implementations, including inherited and trait methods. Modular package models may instead use a concrete fail-closed `getTable()` matching a literal `config('package.table', 'default_table')` against a finite set of literal table names, with each matching arm returning that exact name and a throwing default. Declare every possible table and its writer in the feature manifest. Arbitrary custom table resolution remains rejected; a consumer must declare every permitted physical target rather than trusting a configuration key to imply ownership. Root and package auxiliary database files, including seeders and factories, must delegate recognized direct durable mutations and transaction boundaries to owning Actions or Persistence classes. Factory definitions and test fixtures remain supported; canonical migrations retain their exemption. Read-through cache operations also require ownership: use an explicit named `Cache::store()` declared in `feature.json`. Arbitrary dynamic dispatch, SQL semantics, object graphs, business-specific authorization, idempotency and external API contracts still require behavioral evidence.

The Laravel 13 consumer verifies generated platform boot, HTTP, real PostgreSQL 19 commit/rollback, extension resolution, verification journeys, invalid ownership, route/config/platform cache parity, Boost publishing and production no-dev boot. The Testbench 11 / Spatie Package Tools consumer verifies generated modular discovery, public API dependencies, test selection, distributed shard receipts, serial/parallel failure controls, custom Composer CI and an explicitly configured nested Laravel host. Fixtures are disposable and not shipped. The local runner does not impose a database server.

## Instruction ablation

Repository-only evaluation:

```sh
php tools/evaluation/run.php prepare /tmp/experiment 5 model-a model-b
php tools/evaluation/run.php run /tmp/experiment /absolute/path/to/agent-adapter
php tools/evaluation/run.php score /tmp/experiment
```

Two repair tasks use randomized neutral IDs, four context arms (none, guideline, skill, both), a shared locked dependency set and sanitized Dune tooling. The executable adapter receives model name and task prompt and starts a fresh agent in its current directory. Use external sandboxing: agents must not access assignments, oracles or other workspaces. Scoring records process exits, elapsed time, context bytes, strict gate and hidden behavior checks. Protected file and tree digests reject changed dependencies, added tests and modified treatment context before and after scoring execution. Evaluation workspaces place PHPUnit/Pest result caches outside the protected dependency tree and initialize Pest’s empty mutation-cache directory before hashing; no dependency paths are excluded from verification. Context bytes are not model token usage. The deterministic smoke workflow proves orchestration only; independent agent efficacy and cross-model judgments have not been collected.

Development: `composer install`, `php bin/dune install`, `composer ci`. Dune's evaluation scripts and executable discovery tooling are included in PHPStan and Rector.
