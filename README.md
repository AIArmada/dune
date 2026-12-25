# Dune

**Agent-first, deterministic architecture governance for Laravel. Development-only enforcement, explicit ownership, strict testing and native AI agent context (with optional Laravel Boost integration).**

Dune is **agent-first**: minimize architectural ambiguity through one canonical implementation path per responsibility, explicit ownership, deterministic discovery and mechanically verifiable rules. Laravel remains the runtime; use native Laravel features and APIs unless they hurt performance. Do not weaken safety or add indirection solely to satisfy a diagnostic. Preserve native behavior; unknown evidence is not a violation.

Dune verifies Laravel applications, standalone packages, modular packages, and Composer monorepos against strict architectural boundaries without adding any runtime dependency to production.

- **Targets:** PHP `^8.6`, Laravel 13, Orchestra Testbench 11
- **Architecture engine:** PHPStan custom rules and AST checks. Mandatory PHPStan Level 8 with only the `missingType.generics` exception, custom ownership rules and optional Larastan inference. Pest supports reconciled tests; consumer owns Pint, Rector and CI services. Dune's own integration CI exercises PostgreSQL 19.
- **Zero production footprint:** Feature metadata is development-only; optional scaffolds use ordinary Laravel service providers. No Dune runtime provider or runtime catalog is required.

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
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune ci
```

Dune runs Level 8 analysis itself in each observed Composer context; consumer analysis configuration cannot lower the level or introduce additional ignores. Run the project's own formatting and refactoring directly. Install Pest in the consumer before running Dune's reconciled tests; Larastan is optional for Laravel-aware inference. Complete applicable route comparison, verification maps/journeys and clean `--no-dev` runtime verification as specified in the canonical protocol. A consumer's `composer test` alone is not the full adoption gate. On dependency updates, read the updated bundled protocol, sync managed development resources, and repeat the gate.

> Use `vendor/bin/dune sync --dry-run` and `vendor/bin/dune sync` for Dune-managed development configuration and agent resources. Composer scripts and CI workflows are consumer-owned; Dune never creates, rewrites or removes them.

---

## Documentation

### Guides for Engineers
- [Architecture](docs/architecture.md) — feature boundaries, optional layout and limits of proof
- [Architectural rules](docs/architectural-rules.md) — every rule ID, trigger, and remediation
- [Resource ownership](docs/resource-ownership.md) — `feature.json` manifests, PHPStan ownership resolution, resource scope and unresolved evidence
- [Application development](docs/application-development.md) — Laravel app setup, native HTTP route registration, console commands, and optimization parity
- [Package development](docs/package-development.md) — focused libraries and modular Testbench packages
- [Monorepo development](docs/monorepo-development.md) — root installations, `packages/*`, and nested Laravel hosts
- [Testing and CI](docs/testing-and-ci.md) — strict Pest discovery, PostgreSQL 19 CI, distributed test sharding, feature maps, and verification journeys
- [Agent guidance and Boost integration](docs/boost-integration.md) — native `AGENTS.md`/skill publishing, `extra.dune.agents`, and optional Laravel Boost reconciliation
- [CLI reference](docs/cli-reference.md) — complete command list and exit semantics
- [Troubleshooting](docs/troubleshooting.md) — fixing common diagnostics without suppressions

---

## Commands

Use the [CLI reference](docs/cli-reference.md) for all commands. For agent navigation, begin with `vendor/bin/dune inventory`, then `feature:context <feature-path>`. Use `diagnose --json` and `explain <diagnostic-id>` to repair exact findings. A resource lookup, such as `inventory table:invoices`, uses the same ownership catalog as enforcement.

The mandatory static gate is `vendor/bin/dune check`; full acceptance is `vendor/bin/dune ci`. Never use an architecture-only check as proof of PHPStan or behavioral acceptance. Invoke Pint and Rector directly if the project uses them.

---

## How Dune Adapts to Your Repository

- **Laravel Applications:** Register ordinary feature providers in `bootstrap/providers.php` or compose them in an existing application provider. Optional `scaffold:feature app <Name> --apply` creates a native provider and feature metadata; verify route/cache parity with `vendor/bin/dune cache:check`.
- **Focused & Modular Packages:** Recognized when `artisan` is absent or symlinked to Testbench. Compose native providers using Composer package discovery and Laravel registration. Optional `scaffold:focused` and `scaffold:feature` create source templates without a runtime catalog.
- **Composer Monorepos:** Install Dune once at the root. Declare extra workspace members using `extra.dune.workspace.members`, including nested Laravel applications. Independent Composer contexts may reuse a namespace; declare deployment domains for independent resource owners. Move test namespaces to `autoload-dev` and keep database factories/seeders in canonical paths.
- **Consumer-owned CI:** Configure your own workflow, services, database isolation and application keys. Invoke `vendor/bin/dune ci`, or `check`, reconciled tests and applicable native cache checks explicitly.

---

## Contributing & Self-Evaluation

To work on Dune itself:

```sh
composer install
php bin/dune install
composer ci
```

The source repository also contains an agent ablation harness (`tools/evaluation/run.php`) comparing context treatments (`none`, `guideline`, `skill`, `both`) across separate control and trial workspaces. Preparation records harness/source provenance, initial workspace hashes, task/context/test hashes, and optional pre-registered protocol metadata; receipts bind first-attempt state, and scoring runs the gate and oracle in a disposable copy. Local digests and the oracle channel provide accident detection and local channel separation, not adversarial authentication: external container/VM sandboxing (filesystem, network, unprivileged user) must be enforced by the caller or adapter before any real comparative claims. The harness authorizes no credentials or paid trial spend.

```sh
mkdir -p /tmp/experiment
php tools/evaluation/run.php prepare /tmp/experiment/control /tmp/experiment/workspaces 5 model-a model-b
php tools/evaluation/run.php run /tmp/experiment/control /absolute/path/to/agent-adapter
php tools/evaluation/run.php score /tmp/experiment/control
```

Control and workspace directories must be new, distinct and not nested; their parent must exist. Receipts use an exact schema bound to the manifest, protocol hash and adapter record — experiments recorded by older harness versions must be re-prepared. When a protocol is registered, its budgets, model snapshot, allowed tools and isolation profile are passed to the adapter via `DUNE_EVAL_*` environment variables and the duration budget bounds the adapter timeout; adapter enforcement of token/tool limits is not independently attested.

Pass `--protocol=<file>` to pre-register model snapshots, tools, budgets, sample size, stopping thresholds and isolation profile (requires clean git provenance unless `--allow-dirty` is supplied for fixture smoke). See [verification notes](docs/testing-and-ci.md) and run `bash tests/evaluation-smoke.sh` to verify the deterministic evaluation harness locally. The reports keep `claimEligibility: false` without external isolation attestation and real independent trials; the smoke run exercises orchestration only and makes no cross-model efficacy claims. Maintainer-triggered measured trials can run on GitHub-hosted runners via `.github/workflows/evaluation-trials.yml` (requires CLI credentials as secrets: `MUSE_AUTH_JSON` — a `muse login` credential file — or `META_API_KEY`, plus `OPENCODE_API_KEY`); when GitHub Actions attestation fields are complete, scoring records them in the report and drops only the sandbox blocker — eligibility still requires adapter-enforcement attestation.

License: [MIT](LICENSE)
