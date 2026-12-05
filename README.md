# Dune

Development-only Laravel Dune enforcement and Laravel Boost resources.

```sh
composer require aiarmada/dune --dev
vendor/bin/dune install
php artisan boost:install # Laravel applications with Boost installed
composer test
```

The installer preserves existing test steps and prepends the mandatory gate. Commit its `.dune` configuration and workflow; configure the `dune` job as a required check in GitHub. `dune sync` regenerates managed files; do not customize them directly. Existing project-specific PHPStan/Rector configurations are not loaded by the mandatory gate; keep additional checks separately. The runner discovers root PSR-4 mappings and `packages/*/composer.json`. It assumes the standard root `vendor` directory. Use `dune rules`, `dune inventory`, `dune architecture`, `dune doctor`, `dune check`, `dune format`, and `dune refactor`. `composer test` runs the gate and existing tests. `dune ci` invokes it.

Ownership and feature boundary checks are static approximations, not proofs of business correctness. Dynamic dispatch, raw SQL, cache-key composition and external contracts require explicit design and integration coverage. This package has no runtime service provider or application scaffolding dependency. Boost discovers the shipped resources using its third-party package convention.

Development: `composer install`, `php bin/dune install`, `composer test`.

The generated workflow checks out the event's source branch and verifies its exact commit before running checks. The Composer test gate is independently validated by `dune ci` before any root script runs. The mandatory test entrypoint calls Pest directly and fails on skipped, incomplete, risky or empty suites. Equivalent unfiltered Pest/Artisan commands (including parallel invocations) are replaced with a single strict serial run; other existing project-specific test steps run afterward.

For conversions, capture `vendor/bin/dune routes:snapshot > before.json` and again after the conversion. `vendor/bin/dune routes:compare before.json after.json` rejects changed methods, domains, URIs, names, middleware order and duplicate counts, while permitting controller relocation. `vendor/bin/dune cache:check` verifies isolated route/config caches and the platform cache when present; run it only in development or CI. `dune inventory` lists feature ownership and declared writers. `dune:check`, `dune:analyse`, `dune:lint`, `dune:architecture` and other namespaced Composer aliases are synchronized by the installer.

`composer arch:check` is also installed as the original Dune verification entrypoint. Feature database writes whose table cannot be statically identified fail closed. A package model may use a configuration-backed `getTable()` instead of a literal table; proving the configuration value is a consumer integration responsibility.

The Laravel consumer workflow installs Dune through a Composer path repository in a disposable Laravel 13 application and verifies HTTP, static enforcement, cache checks, and Boost publishing to Codex. The process adapter is isolated under Drivers behind its contract.

Generated Laravel bootstrap and framework caches are excluded from formatting and Rector. HTTP feature route groups must explicitly set middleware, URI prefix and route-name prefix; the check recognizes Laravel Route facade groups, including nested groups.

Run `vendor/bin/dune coverage` (or `composer dune:coverage`) for the machine-readable source audit. It distinguishes enforced, partial, judgment-only and pending requirements; it is not a claim of universal semantic enforcement. Modular writes to an unresolved database or store target fail closed: use a named provable table or store in the owning action.

Run `vendor/bin/dune verify:map` to validate the source specification’s four feature-map sections. The mandatory check validates maps whenever `verify/feature-map` exists. This proves document structure, not journey completeness.

Dune refuses a direct production dependency or imports of its tooling from consumer production sources. Overridden query targets, ambiguous model targets, raw statements, and pivot or multi-model writes without a provable single target are rejected by modular ownership enforcement; use an explicit owned table operation instead.

The scanner recognizes literal fully qualified class names and fully qualified PHPDoc references, not just imports. Known injected HTTP/SDK/process/filesystem runtime types are isolated from features. Symlinked source entries and managed configuration are rejected, and Laravel application source discovery requires `App` mapped to `app/`.

Feature API boundaries apply across discovered monorepo packages, not just inside one namespace. Durable writes in root route and configuration files must delegate to owning actions.
