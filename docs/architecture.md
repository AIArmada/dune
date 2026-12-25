# Architecture

Dune is development-only governance for native Laravel applications and Composer packages. It reduces agent decision space through predictable feature identity, logical ownership, public boundaries, deterministic navigation and verified changes. Laravel owns execution; prefer native Laravel features and APIs unless they hurt performance.

## Laravel-native first

The canonical Laravel-native policy ships with the Dune skill in [laravel-native-first.md](../resources/boost/skills/dune-development/references/laravel-native-first.md). Prefer native Laravel APIs and idioms by default, confirm APIs against the installed Laravel major version, avoid reimplementing built-in Laravel facilities with custom or plain-PHP substitutes, keep wrappers thin, and explain any genuinely required non-native deviation in the change description. Native Laravel behavior is valid by default.

## What Dune enforces

- A class follows its actual Composer PSR-4 mapping. Local namespace resolution is contextual to each Composer installation.
- Feature manifests declare unique logical resource owners within a deployment domain and intentional exports. The feature's `Api/` directory is public by convention; other classes are private unless explicitly exported.
- Proven private cross-feature dependencies, forbidden package-to-host references, confirmed foreign durable mutations and direct schema mutations outside migrations fail.
- PHPStan Level 8 is mandatory, with only `missingType.generics` ignored. This is native PHPStan analysis, not a Dune-specific type system.
- Dune is installed only in root `require-dev`. Test selection, diagnostic suppression and managed configuration cannot be used to manufacture a pass.

See [the active rules](architectural-rules.md), [ownership evidence](resource-ownership.md) and [verification contract](testing-and-ci.md).

## Feature locality

For a multi-capability source root, group related code in `Features/<Feature>/`. Focused packages can use one source-root manifest. Use native Laravel providers and create only the directories that fit the feature. This is an example, not a mandatory class-shape or layer schema:

```text
app/Features/Billing/
  feature.json
  FeatureServiceProvider.php
  Api/
  Actions/
  Models/
  Routes/
  Config/
```

Dune does not prescribe action finality, readonly classes, repositories, model lifecycle, dependency injection style, native container usage, route groups, transaction placement, or where in the owning feature a valid write occurs. Models may be exported intentionally. Providers are optional development scaffolds; native application or package composition remains the runtime authority.

## Boundaries of proof

Static evidence is not runtime behavior. A confirmed contradiction blocks; unresolved dependency or ownership evidence is visible and requires focused behavioral verification. No diagnostic is not proof of authorization, database connection identity, atomicity or concurrency safety. Do not rewrite valid native Laravel merely to make a checker infer more.

Use real Laravel and package tests to verify intended behavior, especially when changing public contracts, writes or route registration. Dune must not be required by a production installation.
