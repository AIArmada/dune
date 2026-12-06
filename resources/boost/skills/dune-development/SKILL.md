---
name: dune-development
description: Work on Laravel Dune feature architecture, package boundaries, ownership or verification.
---

Run `vendor/bin/dune inventory`, `vendor/bin/dune rules`, and `vendor/bin/dune architecture` to inspect the actual project. Use feature-owned concrete actions and pure contracts. Decide business invariants, authorization, transaction boundaries and retry semantics from the use case; prove them with observable Pest tests. For conversions compare before/after routes, persisted behavior and caches. Run `composer test`; never silence diagnostics. Keep external APIs aligned with official provider contracts.

## Adopt or convert

Preview the relevant `dune scaffold:app`, `dune scaffold:package <source-root>` and `dune scaffold:feature <source-root> <Name>` commands before applying. Register the generated application provider once; modular packages register and boot their own modules without changing host globals. Keep feature manifests authoritative for every durable resource and permitted writer. Use concrete actions locally, immutable API contracts at real boundaries, and host/driver adapters for external SDKs.

For conversion, record the existing route identities and observable behavior, inventory capabilities and ownership, move one complete capability at a time, update callers directly and delete superseded code. Compare route snapshots and prove authorization, transaction rollback, retry idempotency and cached/uncached behavior. Never introduce a compatibility alias or suppress a mechanical diagnostic.

## Verify and correct

Use the four-heading Feature Map and project-owned journey commands in `verify/harness.json`. Preview `dune verify:run <journey> --dry-run`; execute the journey against an isolated disposable environment, retain its action/response/persistence evidence, and inspect application/browser errors. Run `dune verify:map`, `dune cache:check` where applicable, and all mandatory quality gates.

When a mistake recurs, prefer changing the architecture so it becomes impossible, then add a type/static rule, then a behavioral test, and keep prose only for genuine judgment calls. Prove new enforcement fails against the bad case and passes against the corrected case. Keep consumer-specific policy in the consumer; never expand generic Dune with product rules.
