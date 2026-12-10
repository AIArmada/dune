# Application Development

Follow the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) first: classify and normalize the repository, install Dune, and load the published agent resources before applying scaffolds. Finish adoption with the full `vendor/bin/dune ci` and applicable behavioral/no-dev verification gates.

For standard Laravel applications (`artisan` is a regular file in the repository root), Dune scaffolds a lightweight modular layout under `app/` so features stay decoupled while using standard Laravel routing, Eloquent, service providers, and Artisan caching.

---

## Initial setup

Preview and optionally create a feature and ordinary Laravel provider:

```sh
vendor/bin/dune scaffold:feature app Orders
vendor/bin/dune scaffold:feature app Orders --apply
```

Register the provider in `bootstrap/providers.php` alongside the existing providers, or register it from an existing application service provider:

```php
<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Features\Orders\FeatureServiceProvider::class,
];
```

Keep existing host-wide settings in your application's own providers, including destructive-command protection, date configuration, and Eloquent strictness where used. The feature manifest is not used for boot or registration. Existing native providers need not be regenerated.

---

## Anatomy of an application feature

Create only the subdirectories each feature actually uses. The following is an illustrative organization, not a mandatory layer or write-placement rule:

```text
app/
├── Features/
│   └── Orders/
│       ├── feature.json             # Development ownership and public metadata
│       ├── FeatureServiceProvider.php
│       ├── Api/                     # Public contracts and domain values
│       ├── Actions/                 # Use-cases & transactions
│       ├── Persistence/             # Optional table/store write helpers
│       ├── Queries/                 # Query-oriented code
│       ├── Models/                  # Native Eloquent models
│       ├── EntryPoints/             # HTTP controllers, Jobs, Console, Livewire/Filament
│       ├── Routes/                  # web.php, api.php, console.php
│       ├── Extensions/              # Optional native extension implementations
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

Use ordinary Laravel provider methods to load feature routes (for example `$this->loadRoutesFrom(__DIR__.'/Routes/web.php')`). If the feature has console routes, require them once from a native provider when `$this->app->runningInConsole()` is true, or use the application's existing console registration. Do not use HTTP route caching to register console commands. Laravel closure commands that bind `$this` use non-static closures:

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

Use Laravel's native `php artisan optimize` and `php artisan optimize:clear`. Dune's development-time cache check compares native routes and middleware without a custom cache.

Before deploying or finishing significant refactors, verify:
1. Feature route and cache parity (`vendor/bin/dune cache:check`).
2. Strict checks and test suite (`vendor/bin/dune ci`).
3. Production install without dev packages (`composer install --no-dev --optimize-autoloader --classmap-authoritative`).

Next: [Resource ownership](resource-ownership.md) · [CLI reference](cli-reference.md) · [Testing and CI](testing-and-ci.md)
