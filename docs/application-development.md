# Applications

```sh
vendor/bin/dune scaffold:app
vendor/bin/dune scaffold:app --apply
vendor/bin/dune scaffold:feature app Orders --apply
```

Register App\\Platform\\PlatformServiceProvider once in bootstrap/providers.php. Do not manually wire each feature.

```text
app/
  Platform/
  Features/Orders/
    feature.json
    FeatureServiceProvider.php
    Actions/
    Api/
    Models/
    Persistence/
    Queries/
    EntryPoints/
    Routes/
  Host/
  Shared/Contracts/
```

Create only the directories needed. Entrypoints validate and authorize, invoke an owning action and map results. Cross-feature callers use immutable Api contracts. Models declare literal owned tables. Route files use explicit closure-based middleware, prefix and name groups. Inspect generated FeatureModule for supported lifecycle locations. Test actual HTTP, persistence, route/cache parity and production no-dev boot.
