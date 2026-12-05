# Dune

Development-only Laravel Dune enforcement and Laravel Boost resources. Requires PHP 8.5, Pest 5 and PHPStan 2.3; generated CI uses PHP 8.5 and Laravel consumers use PostgreSQL 19.

```sh
composer config repositories.dune vcs https://github.com/AIArmada/dune
composer require aiarmada/dune:dev-feat/executable-dune --dev
vendor/bin/dune install
php artisan boost:install # Laravel applications with Boost installed
composer test
```

While the package is unpublished, the example uses the current development branch directly. The installer preserves existing test and CI steps after their mandatory gates. Run `vendor/bin/dune install --dry-run` or `vendor/bin/dune sync --dry-run` for a JSON preview of changed managed paths without writing. Commit its `.dune` configuration and workflow; configure the `dune` job as a required check in GitHub. `dune sync` regenerates managed files; do not customize them directly. Existing project-specific PHPStan/Rector configurations are not loaded by the mandatory gate; keep additional checks separately. The runner discovers root PSR-4 mappings and `packages/*/composer.json`. It assumes the standard root `vendor` directory. Use `dune rules`, `dune inventory`, `dune architecture`, `dune doctor`, `dune check`, `dune format`, and `dune refactor`. `composer test` runs the gate and existing tests. `dune ci` invokes it.

Ownership and feature boundary checks are static approximations, not proofs of business correctness. Dynamic dispatch, raw SQL, cache-key composition and external contracts require explicit design and integration coverage. This package has no runtime service provider or application scaffolding dependency. Boost discovers the shipped resources using its third-party package convention.

Development: `composer install`, `php bin/dune install`, `composer test`.

The generated workflow fetches the event's source history, detaches at the exact event commit and verifies it before running checks. A later branch update cannot change the revision under test. Laravel and Testbench consumer workflows provision PostgreSQL 19 with disposable CI-only credentials, enable pdo_pgsql and verify the actual major version. The local runner does not impose a database server; other required services remain project-specific. The generated job validates the managed files directly with `dune doctor` before invoking `composer ci`. Its mandatory Dune gate runs the full test suite and application cache checks before any preserved custom CI steps. The mandatory test entrypoint calls Pest directly and fails on skipped, incomplete, risky or empty suites. Equivalent unfiltered Pest/Artisan commands and single-step aliases (including parallel/compact invocations) are replaced with a single strict run. Serial execution is the default; set `DUNE_TEST_PROCESSES=4 composer test` to opt into bounded parallel workers (1–32). The discovery and failure gates remain mandatory. Ensure worker database and other resource isolation before enabling parallel execution. Named aliases remain available; filtered runs, root-level executable wrappers such as `./pest`, and multi-step project-specific checks are preserved afterward.

For conversions, capture `vendor/bin/dune routes:snapshot > before.json` and again after the conversion. `vendor/bin/dune routes:compare before.json after.json` rejects changed methods, domains, URIs, names, middleware order and duplicate counts, while permitting controller relocation. `vendor/bin/dune cache:check` verifies isolated route/config caches and the platform cache when present; run it only in development or CI. `dune inventory` lists feature ownership and declared writers. `dune:check`, `dune:analyse`, `dune:lint`, `dune:architecture` and other namespaced Composer aliases are synchronized by the installer.

`composer arch:check` is also installed as the original Dune verification entrypoint. Feature database writes whose table cannot be statically identified fail closed. A package model may use a configuration-backed `getTable()` instead of a literal table; proving the configuration value is a consumer integration responsibility.

The Laravel consumer workflow installs Dune through a Composer path repository in a disposable Laravel 13 application and verifies HTTP, static enforcement, cache checks, and Boost publishing to Codex. The process adapter is isolated under Drivers behind its contract.

Generated Laravel bootstrap and framework caches are excluded from formatting and Rector. HTTP feature route groups must explicitly set middleware, URI prefix and route-name prefix; the check recognizes Laravel Route facade groups, including nested groups.

Run `vendor/bin/dune coverage` (or `composer dune:coverage`) for the machine-readable source audit. It distinguishes enforced, partial, judgment-only and pending requirements; it is not a claim of universal semantic enforcement. Modular writes to an unresolved database or store target fail closed: use a named provable table or store in the owning action.

Run `vendor/bin/dune verify:map` to validate the source specification’s four feature-map sections. The mandatory check validates maps whenever `verify/feature-map` exists. This proves document structure, not journey completeness.

Dune refuses a direct production dependency or imports of its tooling from consumer production sources. Overridden query targets, ambiguous model targets, raw statements, and pivot or multi-model writes without a provable single target are rejected by modular ownership enforcement; use an explicit owned table operation instead.

The scanner recognizes literal fully qualified class names and fully qualified PHPDoc references, not just imports. Known injected HTTP/SDK/process/filesystem runtime types are isolated from features. Symlinked source entries and managed configuration are rejected, and Laravel application source discovery requires `App` mapped to `app/`.

Feature API boundaries apply across discovered monorepo packages, not just inside one namespace. Durable writes in root route and configuration files must delegate to owning actions.

## Instruction ablation

The repository-only `tools/evaluation/run.php` prepares two representative repair tasks across four arms (no Dune context, guideline only, skill only, both), neutral randomized workspace IDs, a model matrix and repetitions. Run `php tools/evaluation/run.php prepare /tmp/experiment 5 model-a model-b`, then `php tools/evaluation/run.php run /tmp/experiment /absolute/path/to/agent-adapter` and `php tools/evaluation/run.php score /tmp/experiment`. The adapter is an executable receiving the model name and task prompt as arguments and running a fresh agent in its current directory. All arms install the same locked dependency set and a sanitized copy of Dune without its Boost text; only the assigned context is written to the workspace. Use external sandboxing to restrict each agent to its workspace; assignment and oracle files must not be accessible to agents. No provider or API credentials are built in. The scorer records actual process exits, elapsed time, context bytes, strict Dune/Pest gate, protected-file integrity and hidden behavior checks. The four-arm comparison measures marginal context effects; the guideline-only arm intentionally retains the original skill reference. Context bytes are not model token usage. The fixture test only validates the harness; independent agent results and cross-model subjective judgments have not been collected.

Discovered source roots share one logical resource ownership registry: duplicate declared table/store identifiers and writes to another root's declared resource fail. This assumes one shared logical deployment namespace for the monorepo; independently installed vendor packages are not discovered by this check.

Manifest module, writer and extension files must declare their exact concrete classes; manual feature-provider/module wiring is rejected in favor of discovery. The separate evaluation smoke workflow uses a deterministic fixture adapter, not AI, to verify installation, repair, scoring and protected-file integrity end to end. Run and score real agent outputs in an isolated disposable environment because those outputs are executable code. Evaluation tooling and tests are excluded from Composer distribution archives.

Production lockfile dependencies, including transitive Dune installation, are rejected. The static checks also cover direct native process/cURL calls in feature or package source, static container service location in Actions, and core/adapter dependencies on features across discovered source roots.

Production Composer autoload entries cannot hide PHP code outside scanned PSR-4 roots. Explicit helper files and classmap entries remain permitted inside those roots; PSR-0, unsafe paths and unscanned entries are rejected. This is a deliberate strict-source-layout policy, not a general Composer restriction.

PHPStan's result cache includes a hash of the current Dune ownership registry, so changing only a manifest invalidates cached ownership results. Known Laravel transaction boundaries are restricted to Actions and schema mutations to migrations; neither check establishes business-specific transaction correctness.

Constant-string dynamic method names and statically provable table/store constants participate in ownership checking. Public boundaries reject known mutable PHP/Carbon value types and internal types from other scanned source roots. The original shallow-readonly limitation remains for arbitrary object graphs.

Laravel application `dune ci` runs the full Composer test gate followed by cache verification. `cache:check` compares uncached and cached route identity automatically and cleans temporary files, rejecting route drift even when both route listings succeed. Consumer CI must supply its application boot environment (including any required services and credentials); existing platform caches are not overwritten.

Unknown dynamic method names on typed Laravel durable-resource receivers and direct PDO query/execute paths fail closed in scanned runtime source. Ordinary explicit reads remain permitted. Additional Laravel and Redis mutation methods participate in ownership checks; opaque Redis scripts/commands cannot prove a single resource in modular code.

Feature HTTP facade route registrations must live in their own Routes directory and inside explicit groups; deferred non-group closures cannot borrow a surrounding group. Console commands use Artisan's distinct registration API. An overridden application feature boot must start with `parent::boot()` and application feature models may not set an empty guarded array. These are conservative, mechanically verifiable conventions for the original Dune rules.

The consumer workflow also installs Dune into a real Laravel 13 / Testbench 11 package monorepo using Spatie Package Tools. A focused package resolves a modular dependency through its public API; the same gate rejects a private dependency and verifies source inventory. The disposable fixture is test-only and does not ship runtime scaffolding.

Feature and Composer JSON documents reject duplicate keys, including Unicode-escaped equivalents, rather than silently accepting the last declaration. The application consumer CI uses a disposable PostgreSQL 19 service to prove commit, rollback and rejection of an unauthorized query-class write. This is behavioral evidence for the fixture only, not a database-engine restriction imposed by Dune.

Bootstrap PHP source participates in mandatory ownership analysis without traversing generated cache files. The PostgreSQL fixture expects a fresh dedicated local `dune` service; it uses ordinary migrations, not database-wide reset commands. The integration test asserts the actual PostgreSQL server major version is 19; the official `postgres:19` image follows the latest patch release in that major series.

The strict test gate checks Pest's selected test list (`--list-tests-xml`) with original file metadata for its generated classes against conventional `*Test.php` files in root and discovered package tests directories before executing the suite. Missing files fail the gate; add each package test directory to the root PHPUnit configuration. Test helpers are not counted. This is file-level coverage of discovery, not proof that every individual assertion or behavior is exercised.

Ownership resolves explicit named target arguments regardless of order, rejecting ambiguous argument unpacking rather than mistaking a SQL alias for the table.

Only canonical `database/migrations` and source-root or feature `Database/Migrations` paths are exempt from write ownership; an Action cannot gain the exemption by nesting a similarly named directory. Package bootstrap paths also participate in discovery and analysis, excluding generated bootstrap caches, and root/package configuration, routes and bootstrap cannot wire private feature types directly.

Recognized Laravel connection SQL calls and raw query fragments require a PHPStan-provable constant SQL template; bind dynamic values separately. Obvious leading SQL mutations disguised as read operations fail. This is not a full PostgreSQL parser or proof of read-only CTEs, functions, multi-statement queries or vendor extensions. Generated package bootstrap cache files are excluded from formatting and refactoring.

Typed class-string receivers participate in ownership analysis. First-class callable captures of recognized durable mutations and raw SQL APIs are rejected in production source, since later invocation can escape the owning class or replace arguments. Ordinary explicit reads remain permitted.

Production PSR-4 roots must not overlap or repeat a namespace across different directories. Identical duplicate declarations are deduplicated; standard Laravel database factory/seeder mappings retain their canonical paths. Symlinked JSON documents are rejected before reading. This strict source-layout convention prevents reclassifying nested feature code as a separate package.

External I/O checks apply throughout application source, including legacy root service/provider directories. Application adapters belong in Host; packages may use Drivers or Host. Only canonical configuration files permit env(), and application models cannot disable mass assignment through an empty guarded array, including abstract model bases.

Package factory/seeder namespace mappings under canonical `database/factories` and `database/seeders` paths must have a matching local capability source; they remain included in database-file checks, not treated as independent packages. Move test-directory PSR-4 entries into `autoload-dev`, where nested test namespaces are supported. This avoids publishing test code in production autoload and misclassifying it as a capability.

Managed Composer test and CI entrypoints disable Composer's process timeout before the mandatory Dune checks, avoiding premature termination of long monorepo suites. Other Composer commands retain their configured timeout; configure a bounded job-level timeout in CI if required.

Bootstrap cache exclusions do not depend on generated cache directory existence. For Laravel, Dune loads Larastan explicitly unless the PHPStan extension-installer metadata actually registers it; an empty stub or unrelated installed extension does not disable analysis.

The mandatory test gate rejects PHPUnit group filters and default suite selection; source checks reject recognizable Pest declaration-chain focus and conditional skip methods. Group labels remain valid for developer-run targeted checks. File discovery is not a general proof of all test cases executing under arbitrary custom plugins.
