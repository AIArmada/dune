# Scaffolding

Scaffolding is optional. Existing valid native Laravel code does not need to be replaced.

| Command | Creates |
| --- | --- |
| `vendor/bin/dune scaffold:focused <source-root> <Name> [--apply]` | An ordinary Laravel service provider at the focused package source root. |
| `vendor/bin/dune scaffold:feature <source-root> <Name> [--apply]` | Development `feature.json` and an ordinary feature `FeatureServiceProvider.php`. |

Use the exact production source root reported by `vendor/bin/dune inventory`, such as `app`, `src` or `packages/billing/src`. Preview without `--apply`; inspect the plan, then apply if needed. Names are PascalCase. Identical files are idempotent. Differing existing files, unsafe paths and symlinked paths are rejected, not overwritten.

Register providers using Laravel's normal `bootstrap/providers.php`, package discovery or application/package provider composition. No runtime catalog, module base or custom cache command is generated. Add native bindings, route loading and host settings as appropriate to the consumer. Development metadata is not used at runtime.

Next: [Application development](application-development.md) · [Package development](package-development.md) · [Runtime components](runtime-components.md)
