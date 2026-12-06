# Architectural rules

Run `vendor/bin/dune rules` and `vendor/bin/dune coverage` for the authoritative identifiers, evidence and limits.

| Rule | Correction |
| --- | --- |
| development-only | Require Dune in require-dev, remove runtime imports |
| strict-types, namespace-path | Declare strict types and use matching PSR-4 paths |
| manifest | Valid feature, concrete local module/writers/extensions |
| feature-private | Use owning feature public Api |
| layer-direction, package-host | Isolate core/adapters; no App imports or host-global mutation from packages |
| api-shape, api-leak | Immutable values and contracts, no internal/framework types |
| action-shape | Concrete final readonly domain action; UI adapters in EntryPoints |
| model-table | Literal owned table or supported finite package config match |
| route-group | Explicit closure-based middleware, prefix, name in owning route file |
| banned-footgun | Remove service location in actions, arbitrary env reads, sleeps, debug calls, class aliases, global unguard |
| no-suppression, comment-hygiene | Fix diagnostics; use types/tests instead of narrative comments |
| architecture.writeOwner | Declare and use concrete writer for actual resource |
| architecture.transactionOwner | Transactions in Actions |
| architecture.schemaMutation | Schema mutations in canonical migrations |
| architecture.rawSql | Statically known SQL templates, bound values |
| feature-map | Required verification map structure |

Repeated references can generate repeated diagnostics. Group by root cause, inspect actual call sites, and reduce suspected false positives to a minimal positive and negative fixture. No blanket waivers. See [coverage registry](../resources/rule-coverage.json) for limitations.
