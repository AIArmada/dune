# Getting Started

Dune is a **development-only** architecture and verification toolkit for PHP 8.6 Laravel applications, modular packages, focused packages, and monorepos. It combines structural AST rules, PHPStan custom-rule ownership analysis, optional Larastan inference, strict Pest test discovery, and isolated route/cache parity checks—without shipping any runtime dependency in production.

Verified targets:
- **PHP**: `^8.6`
- **Frameworks**: Laravel 13, Orchestra Testbench 11
- **Architecture tooling**: PHPStan and PHP-Parser, installed with Dune. Consumer selects its ordinary analysis level and optional Larastan, Pest, Pint and Rector dependencies.
- **Integration CI**: Dune's own workflows exercise PostgreSQL 19; consumer CI services remain consumer-owned.

---

## Quick installation

Until tagged releases are published, require `aiarmada/dune` from its repository as a `dev` dependency:

```sh
composer config repositories.dune vcs https://github.com/AIArmada/dune
composer require aiarmada/dune:dev-main --dev
```

Composer require alone does not publish agent context or configure the project. Read the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) (bundled at `vendor/aiarmada/dune/resources/boost/skills/dune-development/references/bootstrap-and-conversion.md`) before runtime changes. Classify the repository, normalize its Composer/test/CI configuration and capture existing Laravel routes before conversion. Next, preview what Dune will configure before writing any files, then install and verify:

```sh
vendor/bin/dune install --dry-run
vendor/bin/dune install
vendor/bin/dune doctor
```

`vendor/bin/dune install` also publishes Dune's native AI agent instructions to `AGENTS.md` and `.agents/skills/dune-development/` without requiring Laravel Boost. If your Laravel application uses [Laravel Boost](boost-integration.md), install Boost's assets and run `vendor/bin/dune sync` afterwards to reconcile them:

```sh
APP_ENV=local APP_DEBUG=true php artisan boost:install --guidelines --skills --no-interaction
vendor/bin/dune sync
vendor/bin/dune doctor
```

Read the published skill and all references; inspect `vendor/bin/dune rules` and `vendor/bin/dune inventory`. Preview/apply the appropriate runtime scaffolds, wire providers, create manifests and migrate existing capabilities by hard cutover. Add real tests, then execute the full completion gate:

```sh
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune ci
```

Install Pest explicitly for reconciled test commands. Run the consumer's ordinary PHPStan and quality commands separately. Complete applicable behavioral verification and a clean `--no-dev` production installation as described in the canonical protocol. Use `composer test` for development feedback, not as the sole adoption gate.

> **Note for brand-new repositories:** Strict test discovery requires at least one real test file before `vendor/bin/dune tests` can pass. Review and commit the generated `.dune/*`, `AGENTS.md`, and `.agents/skills/dune-development/` files alongside your first feature or package test.

---

## Choosing your layout

Dune adapts to four project shapes. Pick the guide that matches your repository:

1. **[Application development](application-development.md)** — standard Laravel apps with a real `artisan` file (`scaffold:feature app <Name>`).
2. **[Package development](package-development.md)** — standalone focused libraries (`scaffold:focused`) or multi-feature Laravel packages (`scaffold:feature`).
3. **[Monorepo development](monorepo-development.md)** — root Composer workspace managing `packages/*` alongside any explicitly declared Laravel host members (`extra.dune.workspace.members`).
4. **[Migration guide](migration-guide.md)** — hard-cutover checklist for bringing an existing repository under Dune governance without compatibility shims.

---

## Development-only guarantee

Dune belongs strictly in `require-dev`. Never import `AIArmada\Dune\*` inside production runtime or configuration files (`app/`, `src/`, `config/`, `routes/`, `bootstrap/`, `database/`).

In production environments, install cleanly without development packages:

```sh
composer install --no-dev --optimize-autoloader --classmap-authoritative
```

Optional source scaffolds are native Laravel providers. Development metadata is not read at runtime.
