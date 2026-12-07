# CLI reference

Run from consumer root with vendor/bin/dune.

| Command | Purpose |
| --- | --- |
| install, sync [--dry-run] | Managed configuration and agent resources |
| doctor | Configuration and agent resource drift detection |
| check | Mandatory static gates |
| architecture | AST and project checks |
| analyse | PHPStan/Larastan |
| lint, format | Pint check/apply |
| refactor | Apply Rector |
| tests | Strict suite |
| ci (test) | Combined CI |
| ci:prepare | Consumer preparation |
| inventory, rules, coverage | Sources, rules, evidence |
| verify:map | Feature map validation |
| verify:run journey [--dry-run] | Runtime journey |
| routes:snapshot | Route JSON |
| routes:compare before.json after.json | Route identity comparison |
| cache:check | Laravel cache parity |
| tests:discover new-directory | Discovery |
| tests:shard discovery index/total new-directory | Shard receipt |
| tests:reconcile discovery shard-directory... | Reconcile |
| scaffold:app [--apply] | Application Platform |
| scaffold:package source-root [--apply] | Package Platform |
| scaffold:focused source-root Name [--apply] | Focused provider |
| scaffold:feature source-root Name [--apply] | Feature |
| scaffold:sync source-root [--apply] | Canonical Platform |

Composer aliases are listed in [README](../README.md#commands). Scaffold, distributed and verify:run commands use the binary directly. platform:cache and platform:clear are application Artisan commands. Nonzero exit indicates failure.
