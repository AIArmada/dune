# Runtime Components

Dune follows a strict **zero-runtime-dependency** architecture. Instead of shipping a Composer runtime package or Laravel auto-discovered provider, Dune generates clean, self-contained PHP templates directly into your repository's `Platform/` directory via `scaffold:app` or `scaffold:package`.

---

## Generated runtime classes

| Component | Responsibility |
| --- | --- |
| `CatalogScanner` | Rejects symlinked source/feature directories and manifests; validates `feature.json` syntax, duplicate keys, concrete local writers/extensions, and `FeatureModule` contracts. For declared native lifecycle models it also checks reflected structural eligibility and literal table identity. Full finite configured getter and parent-call proof remains in the development-time AST catalog; no runtime AST engine is installed. |
| `FeatureCatalog` | Loads and caches the catalog (`bootstrap/cache/platform.php` or `APP_PLATFORM_CACHE` in apps, in-memory cache in packages), rejecting traversal and NUL bytes in overrides and walking full path ancestors to reject symlinked caches. Native macOS `/tmp` and `/var` are permitted only when they resolve exactly to `/private/tmp` and `/private/var`; descendant symlinks remain prohibited. |
| `FeatureModule` | Base class extended by app `FeatureServiceProvider` instances (`parent::boot()` first statement if overridden) or contract implemented by package `FeatureModule` classes. |
| `ExtensionRegistry` | Resolves concrete extension class names declared in `feature.json` slots through Laravel's container cleanly. |
| `PlatformServiceProvider` | Generated for Laravel applications; registers discovered feature modules, binds `ExtensionRegistry`, and integrates `platform:cache` / `platform:clear` into `optimize`. |
| `CacheCommand` & `ClearCommand` | Artisan commands (`platform:cache`, `platform:clear`) matching `APP_PLATFORM_CACHE` overrides cleanly without touching symlinks. |

Focused packages (without modular features) generate a minimal service provider via `scaffold:focused` and need no `Platform/` directory at all.

---

## Keeping templates synchronized (`scaffold:sync`)

Do not diverge manually inside generated generic `Platform/` files. When updating `aiarmada/dune`, preview and apply canonical template updates cleanly:

```sh
vendor/bin/dune scaffold:sync app          # preview diffs only
vendor/bin/dune scaffold:sync app --apply  # update known Platform/ files only
vendor/bin/dune format && vendor/bin/dune refactor && vendor/bin/dune format
vendor/bin/dune check && composer test
```

`scaffold:sync` updates only known template files under `Platform/`. It never modifies your `feature.json` manifests, `FeatureServiceProvider`/`FeatureModule` implementations, or `bootstrap/providers.php`.

---

## Production build hygiene

Because Dune compiles and runs only in development/CI, production builds should always install dependencies from a clean checkout without stale development `bootstrap/cache/packages.php` or `services.php` artifacts:

```sh
rm -f bootstrap/cache/*.php
APP_ENV=production composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --classmap-authoritative
php artisan platform:cache
php artisan route:list --json
```

Next: [Scaffolding](scaffolding.md) · [Testing and CI](testing-and-ci.md)
