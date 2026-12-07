# Getting started

Dune is development-only governance for PHP 8.5 Laravel projects. Laravel 13 and Testbench 11 are verified. Its dependencies include Pest 5.3.7+, PHPStan 2.3.5+, Larastan, Pint and Rector. Generated Laravel CI uses PostgreSQL 19.

```sh
composer config repositories.dune vcs https://github.com/AIArmada/dune
composer require aiarmada/dune:dev-main --dev
vendor/bin/dune install --dry-run
vendor/bin/dune install
vendor/bin/dune doctor
composer test
```

Until a stable release exists, commit the resolved Composer lockfile revision. Review and commit generated configuration and agent resources (AGENTS.md and .agents/skills/dune-development/SKILL.md). Boost is optional; see [agent guidance](boost-integration.md). A new project needs real tests before the full gate can pass. Choose an [application](application-development.md), [package](package-development.md) or [monorepo](monorepo-development.md) layout. Existing projects should follow the [migration guide](migration-guide.md). Production installs with --no-dev; Dune is not a runtime library.
