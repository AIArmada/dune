# Dune

**Agent-first, deterministic architecture governance for Laravel. Development-only enforcement, explicit ownership, strict testing and native AI agent context (with optional Laravel Boost integration).**

Dune is **agent-first**: minimize architectural ambiguity through one canonical implementation path per responsibility, explicit ownership, deterministic discovery and mechanically verifiable rules. Laravel remains the runtime; use native Laravel mechanisms where they fit the canonical path. Do not weaken safety to accommodate arbitrary Laravel patterns or add indirection solely to satisfy a diagnostic.

Dune verifies Laravel applications, standalone packages, modular packages, and Composer monorepos against strict architectural boundaries without adding any runtime dependency to production.

- **Targets:** PHP `^8.6`, Laravel 13, Orchestra Testbench 11
- **Bundled governance stack:** Pest, PHPStan (level 8), Larastan, Laravel Pint, Rector, PostgreSQL 19 (for generated CI). Exact dependency constraints are maintained in [composer.json](composer.json)
- **Zero production footprint:** Generates self-contained `Platform/` templates inside your repository and publishes no auto-discovered runtime service providers.

---

## Quick Start

Install Dune as a development dependency (using the VCS repository while pre-release):

```sh
composer config repositories.dune vcs https://github.com/AIArmada/dune
composer require aiarmada/dune:dev-main --dev
```

**Do not stop after Composer require.** Before changing runtime code, humans and agents must read the bundled [canonical bootstrap and conversion protocol](resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) (installed at `vendor/aiarmada/dune/resources/boost/skills/dune-development/references/bootstrap-and-conversion.md`). Classify and normalize the repository; for existing Laravel applications capture the original route inventory before conversion. Then:

```sh
vendor/bin/dune install --dry-run
vendor/bin/dune install
```

`vendor/bin/dune install` also publishes Dune's native AI coding agent guidelines (`AGENTS.md`) and `dune-development` skill (`.agents/skills/dune-development/`, including `SKILL.md` and `references/`) without requiring Laravel Boost. See [Agent guidance and Boost integration](docs/boost-integration.md) for configuring additional agent targets via `extra.dune.agents` or integrating with optional Laravel Boost (`vendor/bin/dune sync` after `php artisan boost:install` / `boost:update`).

Next, read the published skill and all references, inspect `vendor/bin/dune rules`, `vendor/bin/dune inventory` and `vendor/bin/dune doctor`, then preview/apply the appropriate scaffolds, wire providers, convert existing code and add tests. Finish with the full adoption gate:

```sh
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune sync
vendor/bin/dune doctor
composer ci
```

Complete applicable route comparison, verification maps/journeys and clean `--no-dev` runtime verification as specified in the canonical protocol. `composer test` alone is not the full adoption gate. On dependency updates, read the updated bundled protocol, sync managed resources and applicable platform templates, and repeat the gate.

> Never hand-edit `.dune/*`, `.github/workflows/dune.yml`, or Dune-managed Composer scripts—use `vendor/bin/dune sync --dry-run` and `vendor/bin/dune sync` whenever layout or dependencies change. Custom Composer steps appended after Dune's mandatory gates in `test` / `ci` (as well as custom aliases like `arch:check` and filtered test commands) are automatically preserved.

---

## Documentation

### Guides for Engineers
- [Getting started](docs/getting-started.md) — installation, supported targets, and choosing a layout
- [Architecture](docs/architecture.md) — layer responsibilities and dependency direction
- [Architectural rules](docs/architectural-rules.md) — every rule ID, trigger, and remediation
- [Resource ownership](docs/resource-ownership.md) — `feature.json` manifests, PHPStan ownership resolution, SQL safety, and cache/filesystem guards
- [Application development](docs/application-development.md) — Laravel app setup, native HTTP route registration, console commands, and optimization parity
- [Package development](docs/package-development.md) — focused libraries and modular Testbench packages
- [Monorepo development](docs/monorepo-development.md) — root installations, `packages/*`, and nested Laravel hosts
- [Scaffolding](docs/scaffolding.md) — dry-run previews and applying `scaffold:*` templates
- [Runtime components](docs/runtime-components.md) — generated `Platform/` classes, `scaffold:sync`, and `--no-dev` production builds
- [Testing and CI](docs/testing-and-ci.md) — strict Pest discovery, PostgreSQL 19 CI, distributed test sharding, feature maps, and verification journeys
- [Agent guidance and Boost integration](docs/boost-integration.md) — native `AGENTS.md`/skill publishing, `extra.dune.agents`, and optional Laravel Boost reconciliation
- [Migration guide](docs/migration-guide.md) — hard-cutover adoption checklist and `verify/harness.json` journeys
- [CLI reference](docs/cli-reference.md) — complete command and Artisan list
- [Troubleshooting](docs/troubleshooting.md) — fixing common diagnostics without suppressions

---

## Commands

Run `vendor/bin/dune diagnose --json` for deterministic, context-aware architectural and PHPStan findings. Use `vendor/bin/dune explain <diagnostic-id>` to inspect an exact live finding. Diagnostics include canonical remediation, examples, forbidden workarounds, preservation requirements and catalog-verified ownership where available. They do not replace `composer ci`.

For a known ownership diagnostic, run `vendor/bin/dune inventory table:invoices` (substitute the reported resource). The same catalog used by enforcement returns its owner, manifest and sorted writers; no source-tree search or Laravel boot is required.

Run via `vendor/bin/dune <command>`:

| Command | Purpose |
| --- | --- |
| `install` / `sync` `[--dry-run]` | Configure `.dune/*`, agent guidelines/skills, Composer scripts, and CI workflows cleanly |
| `doctor` | Check managed configuration, script, and agent-resource integrity |
| `check` / `architecture` / `analyse` | Run mandatory static gates, AST checks, or PHPStan/Larastan ownership analysis |
| `diagnose` / `explain <diagnostic-id>` | Structured remediation and exact live finding lookup; see [diagnostic options](docs/cli-reference.md#structured-diagnostics) |
| `lint` / `format` / `refactor` | Verify or apply Pint styling and Rector upgrades |
| `tests` / `ci` | Execute strict Pest suite (no skips, TIA disabled) / full CI including Laravel `cache:check` |
| `ci:prepare` | Invoke optional project-owned `dune:prepare` CI hook |
| `inventory` / `rules` / `coverage` | Inspect discovered roots/owners, rule summaries, and the [coverage registry](resources/rule-coverage.json) |
| `verify:map` / `verify:run <journey>` | Validate `verify/feature-map/*.md` structure / execute declared verification journeys |
| `tests:discover` / `tests:shard` / `tests:reconcile` | Capture full test inventory, run shards with SHA-256 receipts, and reconcile distributed CI reports |
| `scaffold:app` / `scaffold:package` / `scaffold:focused` / `scaffold:feature` / `scaffold:sync` | Preview (`--dry-run` default) or `--apply` canonical consumer source templates |
| `routes:snapshot` / `routes:compare before.json after.json` | Verify Laravel route identity across architectural migrations |
| `cache:check` | Verify isolated `platform:cache`, `config:cache`, and `route:cache` parity without modifying live `bootstrap/cache/` files |

Composer aliases `composer dune:<command>` are installed for `check`, `tests`, `ci`, `ci:prepare`, `architecture`, `analyse`, `lint`, `format`, `refactor`, `doctor`, `sync`, `inventory`, `rules`, `coverage`, `verify:map`, `cache:check`, `routes:snapshot`, and `routes:compare`. Run `scaffold:*`, `verify:run`, and distributed `tests:*` commands directly via `vendor/bin/dune`.

---

## How Dune Adapts to Your Repository

- **Laravel Applications:** Root `artisan` real file. Run `scaffold:app --apply`, register `App\Platform\PlatformServiceProvider` once in `bootstrap/providers.php`, add features with `scaffold:feature app <Name> --apply`, and verify route/cache parity with `vendor/bin/dune cache:check` (`Routes/console.php` uses non-static `Artisan::command` closures so `php artisan optimize` preserves commands and schedules cleanly).
- **Focused & Modular Packages:** Recognized automatically when `artisan` is absent or symlinked to `vendor/bin/testbench`. Focused packages scaffold a clean service provider without a platform catalog; modular packages scaffold `<src>/Platform/` and wire `FeatureCatalog::load()` + `ExtensionRegistry` + `FeatureModule` without touching host globals (`package-host`) or importing `App\*`.
- **Composer Monorepos:** Install Dune once at the root. Configure an optional nested Laravel host app via `"extra": { "dune": { "application": "demo" } }`, move test namespaces to `autoload-dev`, keep database factories/seeders in canonical paths, and keep resource ownership (`table:*`, `store:*`) unique across all discovered roots.
- **Custom CI (`extra.dune.ci`):** Set `"extra": { "dune": { "ci": "external" } }` in `composer.json` and delete `.github/workflows/dune.yml` if your repository maintains its own workflow. By default, Laravel and Testbench CI provisions PostgreSQL 19, verifies the live server version, enforces a safe `DB_DATABASE`, generates an ephemeral `APP_KEY` for Laravel applications, and optionally runs your `dune:prepare` script.

---

## Contributing & Self-Evaluation

To work on Dune itself:

```sh
composer install
php bin/dune install
composer ci
```

Dune also ships a repository-only agent ablation harness (`tools/evaluation/run.php`) comparing context treatments (`none`, `guideline`, `skill`, `both`) across separate trial workspaces using pre- and post-execution SHA-256 tree digests. Because the harness invokes the adapter directly with its working directory set to the workspace, external sandboxing (container/VM filesystem and network isolation) must be enforced by the caller or adapter:

```sh
php tools/evaluation/run.php prepare /tmp/experiment 5 model-a model-b
php tools/evaluation/run.php run /tmp/experiment /absolute/path/to/agent-adapter
php tools/evaluation/run.php score /tmp/experiment
```

See [README notes on verification](docs/testing-and-ci.md) and run `bash tests/evaluation-smoke.sh` to verify the deterministic evaluation harness locally. (The smoke run exercises harness orchestration only; cross-model efficacy judgments remain out of scope.)

License: [MIT](LICENSE)
