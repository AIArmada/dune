# Resource ownership

Declare the feature responsible for each logical durable resource. Native Laravel implementation stays inside the responsible feature; no individual class authorization list or mandatory persistence directory exists.

## Metadata

```json
{
  "schema": 1,
  "name": "Billing",
  "owns": ["table:invoices", "table:invoice_lines", "store:billing-cache"],
  "exports": ["Models/Invoice.php", "Events/InvoiceIssued.php"]
}
```

Place the manifest in `Features/Billing/feature.json` or at a focused source root such as `src/feature.json`. A focused root cannot overlap nested features. The manifest contains only `schema`, `name`, a unique list of `owns`, and optional exact feature-relative class-file `exports`. Duplicate claims, unsafe paths, unknown keys and old object-shaped writer declarations are invalid. An empty list is valid. The manifest is development metadata, not runtime registration.

A logical resource has at most one owner in a deployment domain. By default the workspace is one domain. Independent hosts may declare exact member sets under `extra.dune.workspace.domains`; a reusable package may participate in several domains. Use `dune inventory table:invoices storefront` to resolve an ambiguous owner. A shared physical cache or disk name is not automatically an exclusive feature resource; declare only intentional logical ownership boundaries.

## Evidence and gate outcomes

- `architecture.writeOwner` identifies a confirmed foreign mutation of a known declared resource from a different declared feature or Composer member. A public model export does not authorize mutation by another feature. Delegate the confirmed foreign operation through the existing owner's public entry surface.
- `architecture.writeOwner.unknown` identifies incomplete target or caller association evidence at a recognized mutation site. Unknown is visible and nonblocking for the structural gate, not evidence of safety. Keep legitimate native model inheritance, scopes, events, callbacks, pivots, transactions and dynamic connection behavior; establish behavioral proof rather than rewriting the implementation to satisfy inference.
- A known mutation of a resource owned by the calling feature does not need an individual writer registration. Outside-feature same-member callers with no established association remain unknown. Unknown or absent resource declarations never invent an owner.
- Tool failures and ordinary PHPStan errors remain blocking. `diagnose --json` exposes separate violation and unknown counts; filtering does not change overall gate status. Raw PHPStan itself represents rule findings as diagnostics and may exit nonzero on unknowns; use Dune's `analyse` or `diagnose` for the classification-aware result.

The analyzer recognizes direct literal query-builder table targets with simple target-preserving predicates, named stores and disks, explicit fresh native model targets and direct static model-builder chains whose model table is a literal nearest declaration (own class, then trait, then inherited) with native-resolved dispatch for the mutation operation, and simple literal SQL INSERT/UPDATE/DELETE targets. A mutable or variable-held model instance, an Eloquent builder generic, a relation generic and a default-named table with no literal declaration are candidates only, never confirmation. Custom dispatch, including overrides of native model methods, magic forwarding, trait adaptations, lifecycle hooks, local scopes, attributes, property hooks and custom builders, leaves the target unconfirmed. A custom table accessor leaves its resource unresolved; a declared connection or connection-resolution override requires independent connection evidence. These are limits of the proof, not requirements imposed on models. Explicitly selected connections, connection-instance receivers without proven default context, and native `Model::on()` with a selected connection remain unresolved even for same-feature writes. A native default connection call with no argument or a proven null argument is not an alternate connection. Pivots, callbacks, scopes, events, runtime retargeting and arbitrary variable-held builder provenance are not confirmed. Every ownership finding carries a structured `reason`: `confirmed_foreign_write`, `unsupported_operation`, `unresolved_connection`, `unconfirmed_target`, `unresolved_resource`, `unresolved_model_table`, `undeclared_resource` or `unresolved_caller`. Recognized mutation sites with unresolved evidence remain unknown; ordinary preparation, callback construction and read fragments do not generate speculative ownership findings. SQL read-shape and literal read-only transaction-control exemptions require direct construction of an exact native Laravel connection class and native method recognition. Base-typed or interface-typed parameters, custom connections, facade or manager forwarding, and unresolved runtime dispatch retain ownership unknowns even for read-shaped SQL. Arbitrary settings, stacked statements, advisory locks and opaque SQL remain outside proof. This is call-site dispatch evidence, not proof of PDO, hooks or callback behavior. For a recognized model mutation, `model_candidate` identifies the inferred model class, including non-final models, builder and relation type parameters, and the using-class context of inherited calls. This is candidate type evidence, not a confirmed runtime receiver. `unresolved_model_table` means the model identity is known but its effective table is not; a custom or configured table accessor never supplies a guessed table. No diagnostic is not proof of runtime safety. No model is required to be final, use a literal table, or remove native behavior for static analysis. Verify physical resource identity and opaque operations using consumer tests.

## Native Laravel and deployment proof

Keep native Eloquent relationships, casts, observers, events, native service providers, transactions, container bindings and SQL where appropriate. Preserve authorization, model scopes, actual connection, locking and rollback behavior. In particular, do not replace Eloquent with a manual query solely to make a target easier to infer. Safe parameter binding remains a consumer security requirement, not a universal Dune architecture template rule.

Logical table names are not proof of distinct physical tables. Test real deployed database/server identity, connection configuration, grammar, prefix, schema/search path and relation identity (for PostgreSQL, resolve qualified relations with `to_regclass` and compare OIDs within the same database). Verify model, migration and query-builder targets agree across supported configurations, including cached config and long-lived workers. Distinct declared logical resources must not alias unexpectedly. For dependent writes, test event vetoes, quiet methods, concurrency, nested transactions and after-commit behavior.

Schema changes belong in canonical Laravel migrations; integration migrations may extend an existing schema when consumer policy permits without claiming duplicate ownership. Factories, seeders and composition files are analyzed in their real member context, not assigned an invented feature. Dune does not establish universal runtime safety.

Next: [Architectural rules](architectural-rules.md) · [Testing and CI](testing-and-ci.md)
