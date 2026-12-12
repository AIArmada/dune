# Testing and CI

Dune enforces strict verification hygiene so skipped tests, silently omitted files, stale caches, or permissive database fallbacks cannot hide broken code.

---

## Quality gates at a glance

| Command | What it runs |
| --- | --- |
| `vendor/bin/dune doctor` | Verifies Dune-managed development configuration and agent resources. |
| `vendor/bin/dune architecture` | AST rules across source, auxiliary files and manifests, plus checks for known suppression directives. |
| `vendor/bin/dune analyse` | Runs PHPStan Level 8 and Dune ownership/schema rules in each observed Composer context. Unknown ownership alone does not block; native type errors and tool failures do. |
| `vendor/bin/dune check` | Requires managed configuration to be free of drift, then runs `architecture`, `analyse`, and `verify:map` (when feature maps exist). |
| `vendor/bin/dune tests` | Runs Pest with strict flags and reconciles JUnit identities against discovered tests. |
| `vendor/bin/dune ci` | Runs the explicit Dune check and fully reconciled test suite, then `cache:check` for every discovered Laravel application. |

---

## Strict Pest execution

Install Pest explicitly in the consumer to use Dune's reconciled test commands. Every run of `vendor/bin/dune tests` applies strict rules automatically:
- **No test impact analysis (`--no-tia`).**
- **Strict failure flags:** `--fail-on-skipped`, `--fail-on-incomplete`, `--fail-on-risky`, and `--fail-on-empty-test-suite` are always active.
- **Zero hidden exclusions:** `phpunit.xml` / `phpunit.xml.dist` cannot declare `defaultTestSuite` or `<groups>` filters, and Pest `->only()`, `->skip*()`, `->todo()`, and PHPUnit skips fail architecture checks.
- **Full inventory reconciliation:** Every conventional `*Test.php` in root and package `tests/` directories (excluding pure abstract declaration-only base test files) must be selected, and dataset counts must match Pest's runtime execution metadata. Keep suites in `*Test.php` files; Pest 5.4 does not provide usable `.phpt` JUnit identities.
- **Optional parallelism:** Serial execution is the default. Once worker database isolation is safe, opt in with `DUNE_TEST_PROCESSES=auto` or any positive integer supported by PHP.

---

## Consumer-owned CI and test services

Dune does not create, edit or remove Composer scripts, CI workflows, consumer PHPStan, Pint or Rector configuration. Its managed gate independently enforces Level 8 and the sole generic-declaration exception; additional consumer quality tools and profiles are independent. The consumer controls dependency installation, test services, database credentials and isolation, application keys, worker allocation and workflow execution. Invoke `vendor/bin/dune ci` from the consumer workflow. Use a disposable test database and verify the required server version. Dune's integration workflow exercises PostgreSQL 19.

## Mandatory PHPStan policy

Dune generates its own managed profile and applies this policy in every observed Composer context:

```neon
parameters:
    level: 8
    ignoreErrors:
        -
            identifier: 'missingType.generics'
            reportUnmatched: false
```

The exception covers only missing generic type declarations; generic misuse, missing iterable value types and all other Level 8 diagnostics remain errors. `reportUnmatched: false` on this specific entry permits a project that has no missing generic declarations. Dune does not include consumer PHPStan baselines, excludes, ignores or lower levels. Only additive `stubFiles`, `scanFiles` and explicit PHP-file `paths` are imported from native PHPStan configuration in the observed Composer context. Relative paths are resolved from the declaring configuration, with native `%currentWorkingDirectory%` and `%rootDir%` (the root PHPStan installation directory) supported. Missing, malformed, symlinked, outside-workspace or out-of-member local evidence fails; unsupported placeholders (including `%configDir%`) and glob expressions in imported entries fail with a literal-path remedy. After validating path syntax and workspace containment, generated `.dune/`, dependency, `.git` and `node_modules` configuration includes and supplemental analysis paths are intentionally skipped before regular-file and symlink validation; executable PHP includes are not executed. Outside-workspace paths always fail, even if they refer to a dependency. Explicit regular-file vendor stubs and scan files are allowed only within observed members and without symlink traversal. Directory entries in consumer `paths` do not replace canonical discovery. PHPStan services, bootstrap scripts, arbitrary includes and policy settings (including PHPDoc certainty) are not imported. Keep additional consumer rules in the consumer's own quality gate. Review stubs for truthful type contracts; run `dune sync` after changing evidence declarations. The managed profile is checked for drift; run `dune sync` rather than editing it. Native PHPStan errors are violations with their original identifiers and locations; global, internal or unidentifiable tool errors block the result. Analysis covers discovered production PSR-4 roots and canonical configuration, routes, migrations, factories, seeders and bootstrap PHP files (not generated cache files or the separately reconciled Pest suite). Installed Larastan is used for Laravel-aware inference. Missing Composer source coverage blocks the result.

---

## Native incremental analysis

Dune retains PHPStan's native cache under `.dune/cache/phpstan/`, separated by the SHA-256 of each observed Composer member path. Each context has a regenerated canonical configuration, native result cache and exclusive process lock. PHPStan's compiled container, temporary files and extension scratch caches are disposable and regenerated on every analysis; only the native result file persists. This directory is disposable development output, not runtime metadata. Never commit it; discard it to force a cold run when no analyses are active. The PHPStan verbose output reports whether the result cache was reused and the number of files selected for reanalysis. Dune still discovers and passes the entire canonical analysis scope every time. PHPStan decides which files and dependencies need reanalysis.

Ownership catalog and installed-context changes invalidate the relevant cache metadata. The ownership rule registers native file dependencies for each model and ancestor source it reads, even when the table was already resolved in the current process. Ordinary unrelated class and trait changes no longer invalidate all ownership findings through a whole-source hash. PHPStan's native dependency tracking handles normal symbol changes.

In consumer CI, restore and save `.dune/cache/phpstan/*/cache/resultCache.php` with separate keys from any consumer PHPStan cache. Use OS and PHP version in the prefix and a unique run/attempt key, with a compatible prefix fallback. Allow saves for completed analyses reporting ordinary violations; PHPStan rejects incomplete results itself. Restore only trusted cache data, never carry untrusted PR caches into privileged workflows. Keep all existing analysis and test gates. See [PHPStan result cache](https://phpstan.org/user-guide/result-cache).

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

Reconciliation normalizes paths across separate checkout directories, checks SHA-256 bindings between `discovery.xml`, `metadata.json`, `junit.xml`, and each `receipt.json`, rejects empty or missing shards, and requires a strict 1:1 execution match with zero skipped or failed tests. CI remains responsible for running every job against the same trusted source revision.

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

## Native resource observations

Use the existing native test suite and verification journeys for deployment-specific ownership evidence. When a diagnostic identifies a model, configuration key or pivot definition, exercise the actual operation against a disposable PostgreSQL deployment and assert which physical tables were mutated. Include alternate supported configuration, cached configuration, connection identity, custom table accessors and retargeting, relation writes, event vetoes and rollback where relevant. Bind evidence to the exact source revision, Composer context, diagnostic ID and tested configuration. Do not include credentials or production records. A passing observation establishes only the executed path and environment; it does not suppress the static ownership unknown or authorize untested paths. The native consumer suite explicitly changes table and pivot configuration at runtime and verifies writes to both physical resources.

## Production proof

Verify from a clean isolated checkout with disposable services:

```sh
APP_ENV=production composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --classmap-authoritative
php artisan optimize
php artisan route:list --json
```

Exercise the application's relevant HTTP requests, migrations, commands, schedules and package discovery. Confirm Dune and development metadata are not needed at runtime. Never run destructive verification against a live production database.

Next: [CLI reference](cli-reference.md) · [Troubleshooting](troubleshooting.md)
