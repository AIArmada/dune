# Scaffolding

Preview by default, apply explicitly.

| Command | Scope |
| --- | --- |
| scaffold:app | Application Platform |
| scaffold:package src | Package Platform |
| scaffold:focused src Quotes | Focused provider |
| scaffold:feature src Billing | Manifest and module |
| scaffold:sync src | Canonical Platform updates |

Use actual PSR-4 paths. Initial scaffolds refuse conflicts and unsafe/symlinked paths. Register application/package providers separately.

```sh
vendor/bin/dune scaffold:sync src
vendor/bin/dune scaffold:sync src --apply
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune check
vendor/bin/dune tests
```

Review diffs and runtime parity. Normalized templates reproduce identical source in verified fixtures. Feature manifests/modules are untouched. Tooling sync (dune sync) manages Composer and .dune configuration, not runtime Platform.
