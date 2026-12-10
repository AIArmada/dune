# Agent Verification, Caching and Distributed CI Reference

## 1. Local & CI command flow

The authoritative post-require sequence and completion gate are in [bootstrap-and-conversion.md](bootstrap-and-conversion.md). Run after implementation changes and before declaring adoption complete:
```sh
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune sync
vendor/bin/dune doctor
composer ci
```
`composer test` is an intermediate development gate; full adoption additionally requires applicable route comparisons, verification maps/journeys and clean no-dev runtime proof. Report unexecuted checks rather than claiming completion.

Gate conditions:
- Never hand-edit `.dune/phpstan.neon`, `.dune/rector.php`, `.dune/pint.json`, `.github/workflows/dune.yml`, Dune-managed Composer scripts, or reserved `dune-development/` skill files; update via `vendor/bin/dune sync` (preview with `--dry-run`). Run `vendor/bin/dune sync && vendor/bin/dune doctor` after `php artisan boost:install` or `boost:update`.
- `Runner::ci()` executes `composer test` with `COMPOSER` pinned to the repo root `composer.json` and `COMPOSER_SKIP_SCRIPTS=false`, then runs `cache:check` when an application directory exists. `doctor` also verifies managed agent resources (`AGENTS.md`, `CLAUDE.md`, `.agents/skills/dune-development/`, and selected `extra.dune.agents` destinations) have zero drift, duplicated blocks, or unowned files.

## 2. Laravel cache parity (`dune cache:check`)

Behavior & invariants:
- Isolates all 5 cache paths into a temporary `0700` directory via env vars: `APP_ROUTES_CACHE`, `APP_CONFIG_CACHE`, `APP_PLATFORM_CACHE`, `APP_SERVICES_CACHE`, `APP_PACKAGES_CACHE`. External `APP_PLATFORM_CACHE` rejects traversal, NUL bytes and symlinks anywhere along its full ancestor path, except validated Darwin system aliases `/tmp` to `/private/tmp` and `/var` to `/private/var`; descendant symlinks still fail. Pre-existing live cache files under `bootstrap/cache/` are never modified or deleted.
- Runs an `APP_PLATFORM_CACHE` preflight probe on `App\Platform\FeatureCatalog::cachePath()` BEFORE invoking `platform:cache` or `platform:clear`. If missing or stale, run `vendor/bin/dune scaffold:sync <app-src> --apply`.
- Zero-route applications skip `route:cache`, still run `platform:cache` (when present) and `config:cache`, verify `routesCached: false` and unchanged route snapshots, and exit `0`. Non-empty apps require route artifact verification and `routesCached: true`.
- Instrumented uncached route capture requires complete, schema-valid, readable, non-symlinked registration and handler provenance with exact signature multiplicity. Project registration is governed even for vendor controllers, redirects, views and custom `/up` routes. Genuine framework health and vendor registrations remain exempt. Route verification checks route identity and middleware parity, not behavioral equivalence.
- Feature console commands and schedules MUST be loaded cleanly once by `App\Platform\FeatureModule::boot()` under `$this->app->runningInConsole()` (`require $root.'/Routes/console.php'`)—never re-`require` it in `FeatureServiceProvider::boot()` and never call `loadRoutesFrom()`. Use non-static `Artisan::command(..., function (): int { ... })` closures so `php artisan optimize` preserves commands and schedules without duplication.

## 3. Verification maps (`verify/feature-map/*.md` + `dune verify:map`)

Required file layout (non-`README.md` `*.md` files under `verify/feature-map/`, regular files only — symlinks rejected):
1. `## Sub-features` — nonempty text/list
2. `## How to get to it (user POV)` — nonempty user flow
3. `## Driving it with <harness>` — MUST begin with literal line `Preconditions:` followed by at least one instruction or fenced command block
4. `## Gotchas` — nonempty constraints/failure modes

Parser rules:
- Exactly these 4 `## ` H2 headings outside code fences (`~~~` or triple-backtick opening lines).
- HTML comments (`<!-- ... -->`) are stripped outside inline backtick spans before checking opening fences or empty sections (`<!-- ... -->`-wrapped fences are ignored rather than treated as code blocks).
- Top-level code fences (` ``` ` or `~~~`) must be explicitly closed before EOF (fences inside container blocks such as blockquotes or list items close automatically when their container ends).
- CommonMark 0.31.2 HTML blocks (Types 1–7, including `<pre>`, `<script>`, `<style>`, `<div>` / block tags, and blank-line-delimited custom tags), link reference definitions (including multiline destinations/titles), and container lazy-continuation rules apply.
- Must not contain real secrets/credentials; non-rendering constructs (empty links, whitespace-only multiline code spans, inline comments, link ref definitions) do not count as visible instructions after `Preconditions:`.

## 4. Verification harness (`verify/harness.json` + `dune verify:run <journey>`)

Required JSON schema:
```json
{
  "schema": 1,
  "journeys": {
    "example": {
      "launch": ["php", "verify/launch.php"],
      "doctor": ["php", "verify/doctor.php"],
      "drive": ["php", "verify/drive.php"],
      "evidence": ["php", "verify/evidence.php"],
      "cleanup": ["php", "verify/cleanup.php"],
      "artifacts": ["verify/evidence/example/proof.json"]
    }
  }
}
```
Execution invariants:
- Each step is a non-empty list of strings (literal argv array; no shell injection).
- Artifact paths must reside cleanly under `verify/evidence/<journey>/`; stale pre-existing artifacts fail BEFORE launch.
- `cleanup` always executes in `finally`; a cleanup failure never masks a primary step exception, and artifacts must survive `cleanup` non-empty and un-symlinked.
- Preview with `vendor/bin/dune verify:run <journey> --dry-run` before running.

## 5. Strict Pest inventory & distributed CI shards

Strict test enforcement (`vendor/bin/dune tests`):
- `phpunit.xml` / `phpunit.xml.dist` cannot declare `defaultTestSuite` or `<groups>` filters.
- Test impact analysis is explicitly disabled (`--no-tia`). Strict failure flags (`--fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-empty-test-suite`) are always active.
- Every `*Test.php` in root/package `tests/` MUST be discovered by Pest, except pure abstract declaration-only `*Test.php` base classes (any concrete class or top-level Pest calls like `it()`/`test()` removes the exemption). Keep suites run via Dune in `*Test.php` files (on Pest 5.4, unsharded `vendor/bin/dune tests` throws `Not an instance of TestMethod` in JUnit on `.phpt` files, while sharded `tests:shard` exits `0` omitting them from JUnit so `tests:reconcile` reports zero executions).
- Empty discovery fails (`Discovery selected no test identities.`).
- Worker parallelism: serial default; opt in via `DUNE_TEST_PROCESSES=auto` or a positive integer supported by PHP; worker capacity and isolation are consumer-owned.

Distributed shard pipeline (parent directories like `artifacts/` must exist before creating new shard/discovery output subdirectories; keep suites run via Dune in `*Test.php` files because on Pest 5.4, sharded `tests:shard` exits `0` while omitting `.phpt` tests from JUnit and `tests:reconcile` then reports zero executions, whereas unsharded `vendor/bin/dune tests` fails with `Not an instance of TestMethod`):
1. Discovery job (full suite checkout):
   ```sh
   mkdir -p artifacts
   vendor/bin/dune tests:discover artifacts/discovery
   ```
   Produces `discovery.xml` + `metadata.json` (`root`, `files`, `identities`) and rejects empty/omitted test files immediately.
2. Each shard job `1/N` .. `N/N`:
   ```sh
   vendor/bin/dune tests:shard artifacts/discovery 1/4 artifacts/shard-1
   ```
   Produces `junit.xml` + `receipt.json` (`schema: 1`, `root`, `index`, `total`, `status`, `discovery` digest, `junit` SHA-256 digest). Choose `N` so every shard receives at least 1 test.
3. Reconcile job:
   ```sh
   vendor/bin/dune tests:reconcile artifacts/discovery artifacts/shard-1 artifacts/shard-2 ...
   ```
   Normalizes discovered and JUnit paths relative to discovery/shard checkout `root` (supporting separate CI runner checkout directories), requires complete shard set `1..N`, exit status `0`, exact SHA-256 digests, zero skipped/incomplete/risky cases, and exact 1:1 execution counts.
