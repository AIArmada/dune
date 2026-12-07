# Scaffolding

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `composer ci` and applicable behavioral/no-dev verification gates.

Dune's scaffolding commands generate canonical consumer source files directly into your PSR-4 directories. **Every scaffold command defaults to a dry-run preview**—no files are modified until you pass `--apply`.

---

## Scaffold commands overview

| Command | Purpose |
| --- | --- |
| `vendor/bin/dune scaffold:app [--apply]` | Generates `app/Platform/` (`CatalogScanner`, `FeatureCatalog`, `FeatureModule`, `ExtensionRegistry`, `PlatformServiceProvider`, `Console/CacheCommand`, `Console/ClearCommand`). |
| `vendor/bin/dune scaffold:package <src> [--apply]` | Generates modular package `<src>/Platform/` without application cache commands or host-global mutations. |
| `vendor/bin/dune scaffold:focused <src> <Name> [--apply]` | Generates a single clean service provider `<src>/<Name>ServiceProvider.php` for a non-modular package. |
| `vendor/bin/dune scaffold:feature <src> <Name> [--apply]` | Creates `Features/<Name>/feature.json` (`schema: 1`) and either `FeatureServiceProvider.php` (apps) or `FeatureModule.php` (modular packages). |
| `vendor/bin/dune scaffold:sync <src> [--apply]` | Updates existing canonical `Platform/` template files while leaving feature code and provider registrations untouched. |

Always pass the actual PSR-4 source directory (e.g., `app`, `src`, or `packages/billing/src` in a monorepo). Feature names must be PascalCase identifiers (for example `Orders`, `Billing`).

---

## Standard workflow

```sh
# 1. Preview without writing
vendor/bin/dune scaffold:app
vendor/bin/dune scaffold:feature app Orders

# 2. Apply changes
vendor/bin/dune scaffold:app --apply
vendor/bin/dune scaffold:feature app Orders --apply

# 3. Format & verify
vendor/bin/dune format
vendor/bin/dune check
vendor/bin/dune sync
vendor/bin/dune doctor
composer ci
```

If an initial `scaffold:app`, `scaffold:package`, `scaffold:focused`, or `scaffold:feature` target file already exists on disk (or traverses a symlink), Dune refuses to overwrite it. Use `scaffold:sync` specifically when upgrading previously generated canonical `Platform/` templates.

> Note: `dune sync` (without `scaffold:`) manages `.dune/` analyzer configs, Composer scripts, and CI workflows—whereas `dune scaffold:sync` updates PHP templates inside your application or package `Platform/` folder.

Next: [Application development](application-development.md) · [Package development](package-development.md) · [CLI reference](cli-reference.md)
