---
name: dune-development
description: Work on Laravel Dune feature architecture, package boundaries, ownership or verification.
---

Run `vendor/bin/dune inventory`, `vendor/bin/dune rules`, and `vendor/bin/dune architecture` to inspect the project. Keep manifests authoritative for resources and permitted writers. Use feature-owned concrete actions, immutable contracts at actual boundaries, and host/driver adapters for external SDKs. Decide business invariants, authorization, transaction and retry semantics from the use case; prove them with Pest. Never silence diagnostics.

## Adopt or convert

Preview `dune scaffold:app`, `dune scaffold:package <source-root>`, or `dune scaffold:feature <source-root> <Name>` before applying. Register the generated app provider once; packages register and boot their modules without changing host globals. For conversion, record routes and observable behavior, inventory ownership, move one capability at a time, update callers and delete superseded code. Compare routes and prove authorization, rollback, idempotency and cache parity. No compatibility aliases.

## Verify and correct

Use the four-heading Feature Map and project-owned commands in `verify/harness.json`. Preview `dune verify:run <journey> --dry-run`; run in a disposable environment, preserve action/response/persistence evidence and inspect application/browser errors. Run `dune verify:map`, applicable `dune cache:check`, and `composer test`.

When a mistake recurs, prefer an architectural correction, then a type/static rule, then a behavioral test; reserve prose for genuine judgment calls. Prove enforcement fails against the bad case and passes against the correction. Keep consumer policy in the consumer.
