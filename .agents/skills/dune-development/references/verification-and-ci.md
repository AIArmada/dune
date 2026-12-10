# Agent Verification, Caching and Distributed CI Reference

## 1. Local & CI command flow

The authoritative post-require sequence and completion gate are in [bootstrap-and-conversion.md](bootstrap-and-conversion.md). Run after implementation changes and before declaring adoption complete:
```sh
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune ci
```
Consumer `composer test` is an intermediate development command; full adoption additionally requires applicable route comparisons, verification maps/journeys and clean no-dev runtime proof. Report unexecuted checks rather than claiming completion.

Gate conditions:
- The dedicated `.dune/phpstan.neon` profile loads Dune custom rules without a prescribed ordinary PHPStan level or ignore list. Dune runs the custom rules independently in each observed Composer context; missing source coverage blocks the result. Separate application installations may share a namespace. Consumer quality profiles and dependencies remain consumer-owned. Run the project's ordinary analysis, formatting and refactoring commands independently; install Pest explicitly for Dune's reconciled tests.
- Never hand-edit `.dune/phpstan.neon` or reserved `dune-development/` skill files; update via `vendor/bin/dune sync` (preview with `--dry-run`). Run `vendor/bin/dune sync && vendor/bin/dune doctor` after `php artisan boost:install` or `boost:update`.
- `vendor/bin/dune ci` runs Dune check and reconciled tests directly, then `cache:check` for every discovered application member. Consumer Composer scripts and CI workflows remain untouched; invoke the appropriate Dune commands from your own workflow. `doctor` also verifies the integrity of managed agent resources.

## 2. Laravel cache parity (`dune cache:check`)

Behavior & invariants:
- Isolates native Laravel `APP_ROUTES_CACHE`, `APP_CONFIG_CACHE`, `APP_SERVICES_CACHE`, and `APP_PACKAGES_CACHE` into a temporary `0700` directory without altering live caches.
- Runs `config:cache`; zero-route apps skip `route:cache`. Non-empty apps require a verified route cache artifact and `routesCached: true`.
- Resolves the HTTP kernel during artisan route capture so expanded middleware can be compared. Compare route identity, middleware order and multiplicity; unchanged empty middleware is valid. Verify authorization and behavior using consumer integration tests.
- Register console commands and schedules once through native Laravel mechanisms. When using feature-local console files, load them from an ordinary provider under `$this->app->runningInConsole()` or retain the application's existing registration. Non-static Artisan closure commands can bind `$this`. Verify command and schedule parity through native `php artisan optimize`.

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
