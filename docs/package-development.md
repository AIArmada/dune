# Packages

Require Dune directly in the package development root. Its published consumers do not install the package's require-dev dependencies.

## Focused

```sh
vendor/bin/dune scaffold:focused src Quotes
vendor/bin/dune scaffold:focused src Quotes --apply
```

Register the provider through Composer discovery if appropriate. A focused package does not require Platform.

## Modular

```sh
vendor/bin/dune scaffold:package src
vendor/bin/dune scaffold:package src --apply
vendor/bin/dune scaffold:feature src Billing --apply
```

The consumer provider loads FeatureCatalog with the package root and namespace, binds ExtensionRegistry using the extensions map, resolves local FeatureModule implementations and calls register and boot at the respective lifecycle stages. Validate the module contract. Native Laravel and Spatie Package Tools lifecycle can implement this; see [working Testbench fixture](../tests/package-consumer.sh).

Packages must not import App or mutate host-global settings. Public APIs use immutable values, not Eloquent models/builders. Keep tests in autoload-dev and canonical package factory/seeders in their database directories. Test the package with a real Laravel host.
