# Runtime components

Dune is a development-only governance tool. Laravel owns runtime behavior: service providers, routing, migrations, Eloquent, container bindings, events, tagged services, configuration and caching. Feature manifests are development metadata and must not participate in application boot or package discovery.

Optional scaffolds create ordinary native providers, not a separate runtime framework. Compose them via `bootstrap/providers.php`, Composer `extra.laravel.providers`, or `$this->app->register(...)` in the consumer's existing provider. Preserve existing host-wide safeguards and configuration through native providers.

## Production verification

From a clean isolated consumer checkout with disposable test services, install only runtime dependencies:

```sh
APP_ENV=production composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --classmap-authoritative
php artisan optimize
php artisan route:list --json
```

Exercise real requests, console commands, schedules, migrations and package entry points as applicable. Verify that Dune is absent from installed packages and that hiding development metadata does not break runtime behavior. For packages verify discovery in a real host. Do not run destructive verification commands on a live production database.

During development, `vendor/bin/dune cache:check` uses isolated native Laravel config and route caches. It compares route identity and middleware order; behavioral equivalence requires additional tests.

Next: [Scaffolding](scaffolding.md) · [Testing and CI](testing-and-ci.md)
