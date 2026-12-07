# Application Development

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `composer ci` and applicable behavioral/no-dev verification gates.

For standard Laravel applications (`artisan` is a regular file in the repository root), Dune scaffolds a lightweight modular layout under `app/` so features stay decoupled while using standard Laravel routing, Eloquent, service providers, and Artisan caching.

---

## Initial setup

Preview the runtime scaffold first, apply it, and register `PlatformServiceProvider` once:

```sh
vendor/bin/dune scaffold:app
vendor/bin/dune scaffold:app --apply
vendor/bin/dune scaffold:feature app Orders --apply
```

Register `App\Platform\PlatformServiceProvider` in `bootstrap/providers.php`:

```php
<?php

declare(strict_types=1);

return [
    App\Platform\PlatformServiceProvider::class,
];
```

> **Important:** Register only `PlatformServiceProvider` in `bootstrap/providers.php`. Never manually register individual `App\Features\*\FeatureServiceProvider` classes there—`PlatformServiceProvider` discovers and boots them cleanly via `FeatureCatalog`.

---

## Anatomy of an application feature

Create only the subdirectories each feature actually uses:

```text
app/
├── Platform/                        # Scaffolded catalog, module base, CLI commands
├── Features/
│   └── Orders/
│       ├── feature.json             # Resource ownership & extensions manifest
│       ├── FeatureServiceProvider.php
│       ├── Api/                     # Public immutable DTOs, interfaces, enums
│       ├── Actions/                 # Concrete final readonly use-cases & transactions
│       ├── Persistence/             # Dedicated table/store write helpers
│       ├── Queries/                 # Read-only queries
│       ├── Models/                  # Final Eloquent models with literal owned tables
│       ├── EntryPoints/             # HTTP controllers, Jobs, Console, Livewire/Filament
│       ├── Routes/                  # web.php, api.php, console.php
│       ├── Extensions/              # Extensions bound to manifest slots
│       └── Config/                  # Feature-owned config files
├── Host/                            # External SDK, HTTP, OS, filesystem adapters
└── Shared/Contracts/                # Shared cross-cutting interfaces & values
```

---

## Feature routes and console commands

### HTTP routes

Every HTTP route inside an application feature belongs under `Features/<Name>/Routes/` inside a same-file closure group declaring non-empty `middleware`, `prefix` (`/` is allowed for root routes), and `name` / `as`:

```php
<?php

declare(strict_types=1);

use App\Features\Orders\EntryPoints\Http\ShowOrderController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web'])
    ->prefix('orders')
    ->name('orders.')
    ->group(function (): void {
        Route::get('/{order}', ShowOrderController::class)->name('show');
    });
```

If you use array syntax (`Route::group([...], ...)`), Laravel uses `'as'` (not `'name'`) as the route-name prefix key. If you use `->withoutMiddleware(...)` on an inner route, valid non-empty middleware must still remain on the route (on Laravel 13.45+, excluding `'Stamp'` or `Stamp::class` strips parameterized variants like `'Stamp:arg'`, whereas Laravel 13.0 retained parameterized entries; Dune applies the stricter 13.45+ check conservatively across Laravel 13.x, while excluding `'Stamp:other'` leaves `'Stamp:live'` active). Static `route-group` checks literal declarations rather than expanding runtime middleware groups; `vendor/bin/dune routes:snapshot` captures resolved routes (hooking `artisan route:list --json -vv` via `auto_prepend_file` so `artisan` bootstrap state is preserved and `HttpKernel` expands `withMiddleware()` groups) for `routes:compare` without failing on empty stacks itself, while `vendor/bin/dune cache:check` verifies uncached-vs-cached route parity with `HttpKernel` resolved and rejects empty resolved middleware on routes matching project namespaces, source/route paths, or recorded project registration or handler provenance (including project `Route::redirect`/`Route::view`, `routes/` closures, nested-host sibling package closures, and project routes using vendor controllers). Instrumented capture requires a readable, non-symlinked, schema-valid provenance document with distinct registration and handler origins and exact route-signature multiplicity; missing, stale, incomplete or unresolved registration evidence fails closed. Genuine vendor routes and framework health checks remain exempt, not custom project routes at `/up`. `routes:compare` and `cache:check` establish route identity and middleware parity, not full behavioral equivalence.

### Console commands and schedules

Generated `App\Platform\FeatureModule::boot()` automatically loads `Routes/web.php`, `Routes/api.php`, and (when `$this->app->runningInConsole()` is true) `Routes/console.php`. Simply create `Features/<Name>/Routes/console.php`—do **not** require `Routes/console.php` again inside `FeatureServiceProvider::boot()` (which would register commands and schedules twice) and never load it with `loadRoutesFrom()`. Inside `Routes/console.php`, write Artisan closure commands as **non-static** closures so Laravel 13's `ClosureCommand` can bind `$this` cleanly:

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('orders:prune', function (): int {
    $this->info('Pruned.');

    return 0;
})->purpose('Prune expired draft orders.');

Schedule::command('orders:prune')->daily();
```

---

## Caching, parity, and verification

The generated `PlatformServiceProvider` registers `platform:cache` and `platform:clear`, which integrate automatically into `php artisan optimize` and `php artisan optimize:clear`.

Before deploying or finishing significant refactors, verify:
1. Feature route and cache parity (`vendor/bin/dune cache:check`).
2. Strict checks and test suite (`composer ci`).
3. Production install without dev packages (`composer install --no-dev --optimize-autoloader --classmap-authoritative`).

Next: [Resource ownership](resource-ownership.md) · [Scaffolding](scaffolding.md) · [Testing and CI](testing-and-ci.md)
