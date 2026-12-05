---
name: dune-development
description: Work on Laravel Dune feature architecture, package boundaries, ownership or verification.
---

Run `vendor/bin/dune inventory`, `vendor/bin/dune rules`, and `vendor/bin/dune architecture` to inspect the actual project. Use feature-owned concrete actions and pure contracts. Decide business invariants, authorization, transaction boundaries and retry semantics from the use case; prove them with observable Pest tests. For conversions compare before/after routes, persisted behavior and caches. Run `composer test`; never silence diagnostics. Keep external APIs aligned with official provider contracts.
