# Testing and CI

Dune enforces strict verification hygiene so skipped tests, silently omitted files, stale caches, or permissive database fallbacks cannot hide broken code.

---

## Quality gates at a glance

| Command | What it runs |
| --- | --- |
| `vendor/bin/dune doctor` | Verifies `.dune/*`, generated CI workflow (unless external), and Composer `test`/`ci` scripts have zero manual drift. |
| `vendor/bin/dune architecture` | AST rules across source, auxiliary files and manifests, plus checks for known suppression directives. |
| `vendor/bin/dune lint` | Runs Pint `--test` and Rector `--dry-run`. |
| `vendor/bin/dune analyse` | Runs PHPStan/Larastan and classifies Dune ownership and schema evidence. Unknown ownership alone does not block; tool failures and other analysis errors do. |
| `vendor/bin/dune check` | Combines `architecture`, `lint`, `analyse`, and `verify:map` (when feature maps exist). |
| `vendor/bin/dune tests` | Runs Pest with strict flags and reconciles JUnit identities against discovered tests. |
| `vendor/bin/dune ci` / `composer ci` | Runs `composer test` with root `COMPOSER` pinned (and `COMPOSER_SKIP_SCRIPTS` cleared) plus `cache:check` for Laravel apps. |

---

## Strict Pest execution

Every run of `vendor/bin/dune tests` applies strict rules automatically:
- **No test impact analysis (`--no-tia`).**
- **Strict failure flags:** `--fail-on-skipped`, `--fail-on-incomplete`, `--fail-on-risky`, and `--fail-on-empty-test-suite` are always active.
- **Zero hidden exclusions:** `phpunit.xml` / `phpunit.xml.dist` cannot declare `defaultTestSuite` or `<groups>` filters, and Pest `->only()`, `->skip*()`, `->todo()`, and PHPUnit skips fail architecture checks.
- **Full inventory reconciliation:** Every conventional `*Test.php` in root and package `tests/` directories (excluding pure abstract declaration-only base test files) must be selected, and dataset counts must match Pest's runtime execution metadata. Keep tests run via Dune in `*Test.php` files: on Pest 5.4, unsharded `vendor/bin/dune tests` throws `Not an instance of TestMethod` in Pest's JUnit subscriber for `.phpt` files, whereas `tests:shard` exits `0` while omitting `.phpt` tests from JUnit so `tests:reconcile` reports zero executions.
- **Optional parallelism:** Serial execution is the default. Once worker database isolation is safe, opt in with `DUNE_TEST_PROCESSES=auto` or any positive integer supported by PHP (or set the `DUNE_TEST_PROCESSES` GitHub Actions variable for generated CI).

---

## Generated CI & PostgreSQL 19

For Laravel applications and packages using Orchestra Testbench, `vendor/bin/dune install` generates `.github/workflows/dune.yml` running **PostgreSQL 19** with a disposable local container (`dune` / `dune-test`), an explicit server-version check, strict `phpunit.xml` validation, and (for Laravel applications) an ephemeral `APP_KEY`:

- `DB_CONNECTION` must remain `pgsql` (when explicitly configured).
- `DB_URL` must stay empty and unforced/compatible with the disposable CI host (`127.0.0.1` / `localhost`, port `5432`).
- `DB_DATABASE` must be declared consistently and safely (never `postgres`, `template0`, or `template1`).

If your repository needs custom CI setup (e.g. Redis, migrations, or extra extensions) after Composer install and before the mandatory gates, define a `"dune:prepare"` script in root `composer.json`. When running in generated PostgreSQL CI, it receives `DUNE_POSTGRES_CONTAINER`.

### Opting out to custom CI

Set `"extra": { "dune": { "ci": "external" } }` in root `composer.json`, delete `.github/workflows/dune.yml`, and run `vendor/bin/dune sync`. Dune continues managing local gates and `.dune/` tooling while your workflow controls CI execution.

---

## Distributed test sharding

For large test suites, split Pest execution across parallel CI runners without losing test-selection guarantees:

```sh
# Ensure the parent directory exists before passing a fresh output directory
mkdir -p artifacts

# 1. Discovery job (publish discovery/ as artifact)
vendor/bin/dune tests:discover artifacts/discovery

# 2. Shard jobs 1..N (publish shard-k/ as artifact)
vendor/bin/dune tests:shard artifacts/discovery 1/4 artifacts/shard-1

# 3. Reconcile job (requires all N shards)
vendor/bin/dune tests:reconcile artifacts/discovery artifacts/shard-1 artifacts/shard-2 artifacts/shard-3 artifacts/shard-4
```

Reconciliation normalizes paths across separate checkout directories, checks SHA-256 bindings between `discovery.xml`, `metadata.json`, `junit.xml`, and each `receipt.json`, rejects empty or missing shards, and requires a strict 1:1 execution match with zero skipped or failed tests. Because Pest 5.4 does not include `.phpt` executions in JUnit (failing unsharded `vendor/bin/dune tests` with `Not an instance of TestMethod`, and silently omitting `.phpt` tests from sharded `tests:shard` JUnit reports so `tests:reconcile` reports zero executions), keep test suites run through Dune in standard `*Test.php` files. CI remains responsible for running every job against the same trusted source revision.

---

## Feature maps (`verify:map`) & verification journeys (`verify:run`)

Keep one Markdown feature map per capability under `verify/feature-map/*.md` (regular files, no symlinks). Each file requires exactly four H2 (`##`) sections outside fenced code blocks and HTML comments:

1. `## Sub-features`
2. `## How to get to it (user POV)`
3. `## Driving it with <Harness>` — must start with the exact line `Preconditions:` followed by steps or command blocks
4. `## Gotchas`

For automated end-to-end verification, define `verify/harness.json` (`schema: 1`) mapping each journey to five literal argv arrays and `verify/evidence/<journey>/` artifacts:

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

Preview with `vendor/bin/dune verify:run checkout --dry-run` before executing. Dune enforces clean artifact paths, guarantees `cleanup` runs in `finally`, and verifies non-empty artifacts survive cleanup. Keep secrets out of verification artifacts.

Next: [CLI reference](cli-reference.md) · [Troubleshooting](troubleshooting.md)
