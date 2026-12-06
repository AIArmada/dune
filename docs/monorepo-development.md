# Monorepos

Install Dune once at the root in require-dev. Root production PSR-4 mappings and packages/*/composer.json manifests must be unambiguous and nonoverlapping. Identical mappings deduplicate. Move centralized test namespaces to autoload-dev and prevent generation from restoring them to production autoload.

A canonical artisan symlink to vendor/bin/testbench is a package entrypoint. For a separate Laravel host, configure:

```json
{"extra":{"dune":{"application":"demo","ci":"external"}}}
```

The top-level host needs its own manifest and real Artisan entrypoint. Install its dependencies, include its tests in the root selected suite and orchestrate its services. Canonical package and root/nested database factories/seeders are auxiliary paths; reject symlinks and unsafe mappings.

Resources are unique across discovered source roots. Shared schema extensions do not create separate table owners. Use actual scaffold paths, e.g. packages/billing/src. Preserve consumer CI, custom policies and service infrastructure using [external CI](testing-and-ci.md).
