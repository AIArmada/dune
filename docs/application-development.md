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
│       ├── Api/                     # Public contracts and domain values
│       ├── Actions/                 # Use-cases & transactions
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

Register HTTP routes with native Laravel. A feature-local route file and a grouped prefix are useful options, not mandatory architectural shapes. For example:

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

Laravel resolves route attributes, middleware and groups at runtime. Preserve the existing registration, authorization and middleware behavior. `vendor/bin/dune routes:snapshot` captures resolved route identity for `routes:compare`; the existing `cache:check` compares cached and uncached route identity and resolved middleware order. Neither establishes full behavioral equivalence; verify access control and route behavior with consumer tests.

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
