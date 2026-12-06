# Runtime components

Dune ships templates, not a production dependency. Generated files are ordinary consumer-owned PHP.

| Component | Role |
| --- | --- |
| CatalogScanner | Validates manifests and discovers features/resources/extensions |
| FeatureCatalog | Catalog load, application cache or package memory lifecycle |
| FeatureModule | App provider base or package lifecycle interface |
| ExtensionRegistry | Resolves local registered extensions through Laravel |
| PlatformServiceProvider | Application feature registration |
| CacheCommand, ClearCommand | Application platform cache lifecycle |

Focused packages can omit Platform. Modular packages register and boot local modules; applications use the generated Platform provider. Feature paths are relative to the production root, including cached catalogs. Application platform cache participates in optimize/clear.

Update canonical source using scaffold:sync, not independent divergent edits. Feature manifests, modules and consumer provider registrations are not overwritten. Build production from a clean checkout without stale development package/service caches:

```sh
composer install --no-dev --optimize-autoloader --classmap-authoritative
```

Verify Dune is absent and routes, bindings and caches still work. The application fixture demonstrates this; each consumer must test its own runtime.
