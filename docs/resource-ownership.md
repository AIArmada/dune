# Resource Ownership

Every durable resource—whether a database table (`table:<name>`) or a cache/filesystem store (`store:<name>`)—belongs to **one feature** declared in `feature.json`. Only concrete classes listed under that resource in `Actions\` or `Persistence\` may mutate it.

---

## Declaring ownership in `feature.json`

```json
{
  "schema": 1,
  "name": "Billing",
  "owns": {
    "table:invoices": [
      "App\\Features\\Billing\\Actions\\IssueInvoice",
      "App\\Features\\Billing\\Persistence\\InvoiceWriter"
    ],
    "store:billing-cache": [
      "App\\Features\\Billing\\Persistence\\InvoiceCache"
    ]
  },
  "extensions": {}
}
```

Manifest validation enforces strict rules (`manifest`):
- Only top-level keys `schema` (`1`), `name` (matching the feature folder name), `owns`, and optional `extensions` are accepted; duplicate JSON keys and symlinks fail immediately.
- Every listed writer must be a concrete PHP class matching its PSR-4 path under that feature's `Actions\` or `Persistence\` directory.
- Across an entire project or monorepo, no two features can claim the same `table:*` or `store:*` resource.

---

## How static ownership resolution works

Dune's PHPStan rule (`architecture.writeOwner`) requires a statically provable resource target at every mutation call site:

1. **Eloquent models (`final` classes only):**
   - Models in applications must declare a literal `protected $table = 'invoices';` without custom `getTable()` overrides.
   - Modular package models may alternatively override `getTable()` with a finite, exhaustive `match (config('pkg.table', 'default'))` expression where **every** arm (plus fallback) returns an exact literal table owned by the feature and a default arm throws, with every table declared in `feature.json`:
     ```php
     public function getTable(): string
     {
         return match (config('ledger.table', 'invoices')) {
             'invoices' => 'invoices',
             'archived_invoices' => 'archived_invoices',
             default => throw new RuntimeException('Unsupported table.'),
         };
     }
     ```
   - Models must not override `setTable()`, `getTouchedRelations()`, `setTouchedRelations()`, `touches()`, or `touchOwners()`, define non-empty `$touches`, or mutate `$this->table` or `$this->touches` (including `$this->touches[]` or `array_push`).
   - Union types (`Invoice|Tag`) pass only when every arm resolves cleanly and the caller owns all resulting tables.

2. **Chained literal builders & stores:**
   - Plain query builders must chain from a literal `DB::table('invoices')->...->update(...)` (variable-assigned plain `Query\Builder` instances fail closed).
   - Eloquent `Model::query()` builders retain their model target unless retargeted. Calling `from()`, `fromRaw()`, `fromSub()`, `setQuery()`, `setModel()`, `setTable()`, `setTouchedRelations()`, `withGlobalScope()`, or `getQuery()->from()` / `toBase()->from()` fails closed.
   - Cache operations—including read-through helpers `remember()`, `rememberForever()`, `sear()`, `touch()`, and `flexible()`—require a named owned store (`Cache::store('billing-cache')->...`). Global destructive methods (`flush`, `clear`, `flushLocks`, `flushdb`, `flushall`, Redis `eval`/`command`/`pipeline`/`transaction`) always fail closed in runtime code.
   - Filesystem disk operations (`Storage::disk('name')->...`) check destination ownership for `copyToDisk()` and **both** source and destination ownership for `moveToDisk()`.

3. **Conditional builders (`when()`, `unless()`, `tap()`, `pipe()`):**
   - Validated both when chained inside a write and when called standalone on an Eloquent model or builder.
   - All callbacks (and optional condition closures or default branches) must statically preserve the builder target using safe query clauses (`where*`, `orderBy*`, `limit`, `lock*`, `withoutScopes`, `select*`, etc.) and must never alias `$q`, pass `$q` to external code, write properties, or rebind targets.

4. **Pivot tables & raw SQL (`architecture.rawSql`):**
   - Parent-table ownership never authorizes `BelongsToMany` pivot mutations (`sync`, `attach`, `detach`, `toggle`, `create`, `save`, etc.). Declare the pivot table in `feature.json` and mutate it through an explicit pivot `Model` or `DB::table('invoice_tag')`.
   - Raw SQL fragments (`*Raw`, `rawValue`, `selectExpression`, `fromQuery`, `new Expression`) require a constant SQL template with bound parameters. SQL reads (`DB::select*`, `scalar`, `cursor`, `fromQuery`) reject mutating statements (`INSERT`/`UPDATE`/`DELETE`/`REPLACE`, modifying CTEs, `EXPLAIN ANALYZE`, stacked `;`, unclosed comments/strings) while allowing `FOR UPDATE` / `FOR NO KEY UPDATE`.

---

## Shared schemas and atomicity

- **Shared schema extensions vs. write ownership:** An integration package migration may conditionally add columns to another package's table when consumer policy permits, **without granting duplicate ownership**. Cross-package callers must invoke narrow owner APIs that enforce authorization and invariants at runtime.
- **Transactions & migrations:** Database transaction methods (`transaction`, `beginTransaction`, `commit`, `rollback`) belong exclusively in `Actions/` (`architecture.transactionOwner`). Schema DDL (`Schema::*`, raw `CREATE`/`ALTER`/`DROP`) belongs exclusively inside canonical `Migration` subclass files under `database/migrations/` or `Database/Migrations/` (`architecture.schemaMutation`). Root and package seeders and factories must delegate direct durable mutations to owning Actions or Persistence classes.

Next: [Architectural rules](architectural-rules.md) · [Runtime components](runtime-components.md)
