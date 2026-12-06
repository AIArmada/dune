# Resource ownership

A manifest declares a feature and its concrete local writers:

```json
{
  "schema": 1,
  "name": "Billing",
  "owns": {
    "table:invoices": [
      "Example\\Ledger\\Features\\Billing\\Actions\\IssueInvoice"
    ],
    "store:billing-cache": [
      "Example\\Ledger\\Features\\Billing\\Persistence\\InvoiceCache"
    ]
  },
  "extensions": {}
}
```

Each writer must exist at its matching path in Actions or Persistence and be concrete. One owner per resource across source roots; multiple concrete writers in that owner are allowed. This is not runtime authorization.

Use a literal protected table, or for modular package models a finite configured getter:

```php
public function getTable(): string
{
    return match (config('ledger.table', 'invoices')) {
        'invoices' => 'invoices',
        'archived_invoices' => 'archived_invoices',
        default => throw new RuntimeException('Unsupported table'),
    };
}
```

Declare every permitted table and its writer, including the fallback. No custom setTable or inherited/trait table overrides. Pivot writes target the actual pivot table. Cache writes including remember use a named Cache::store resource. Prefer typed Eloquent builders or chained literal DB::table targets; unresolved targets fail closed.

## Shared schema

Physical table ownership, schema extension and runtime write authorization are distinct. Conditional integration migrations may extend a shared table subject to consumer migration policy. That does not grant a second table owner or independent write rights. Expose narrow generic owner APIs with tenant/provider checks. Other packages supply business policy through typed requests, not unrestricted models or builders. Dune does not offer delegated column-level write authorization.

## Atomicity

Actions own transactions; concrete persistence implements writes. Do not declare abstract Eloquent bases as writers to hide inherited save/delete. Preserve authorization, row locks, stale-update detection, rollback and audit when moving mutations. Test negative controls and concurrent writes. Canonical migrations own schema changes; seeders/factories delegate direct durable writes to owning actions.
