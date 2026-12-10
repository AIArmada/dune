# Resource Ownership

Every durable resource—whether a database table (`table:<name>`) or a cache/filesystem store (`store:<name>`)—belongs to **one feature** declared in `feature.json`. Only concrete classes explicitly listed under that resource may mutate it: `Actions\` and `Persistence\` are the general write boundaries; a final native `Models\` class may be declared only for its own bounded Eloquent lifecycle.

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
- Every listed writer must be a concrete PHP class matching its PSR-4 path under that feature's `Actions\` or `Persistence\` directory, or an explicitly declared native lifecycle model in `Models\` as described below.
- Within a deployment domain, no two features can claim the same `table:*` or `store:*` resource. By default the workspace is one domain. For independent deployments, declare `extra.dune.workspace.domains` as a map from domain name to exact member directories (`.` for the root). A package may participate in multiple domains. Use `dune inventory <resource> <domain>` when an unqualified lookup is ambiguous. These declarations describe logical ownership, not physical database connection identity.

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
   - All callbacks (and optional condition closures or default branches) must preserve the builder target using an explicit allowlist of verified Laravel methods, not method-name prefixes. Native methods and supported forwarding to the underlying Query Builder are checked against their declarations, model scope collisions, custom overrides and macro registrations visible in scanned project source. Opaque runtime macro registration and external dispatch remain outside static proof. Never alias `$q`, pass `$q` to external code, write properties, or rebind targets. Use ordinary conditional statements around legitimate model scopes when the callback proof cannot establish them; do not replace `Model::query()->toBase()` with `DB::table()` as a drop-in rewrite because the latter omits model global scopes.

4. **Pivot tables & raw SQL (`architecture.rawSql`):**
   - Parent-table ownership never authorizes `BelongsToMany` pivot mutations (`sync`, `attach`, `detach`, `toggle`, `create`, `save`, etc.). Declare the pivot table in `feature.json` and mutate it through an explicit pivot `Model` or `DB::table('invoice_tag')`.
   - Raw SQL requires constant templates and bound parameters. Only exact `Illuminate\Database\Query\Expression` constructions with constant safe fragments are accepted; subclasses, custom `Illuminate\Contracts\Database\Query\Expression` implementations, Expression-capable anonymous/dynamic constructions, custom `raw()` overrides and opaque factory expressions fail closed. Raw fragments (`*Raw`, `rawValue`, `selectExpression`, `DB::raw`) reject any unquoted semicolon, malformed lexical tokens, Unicode-escaped identifiers, DML/DDL and known PostgreSQL side-effect function calls. SQL reads (`DB::select*`, `scalar`, `cursor`, `fromQuery`) also reject modifying CTEs, non-read verbs, `EXPLAIN ANALYZE`, stacked statements and known PostgreSQL side-effect functions (durable, sequence, session, advisory-lock, notification, replication and operational), while allowing `FOR UPDATE` / `FOR NO KEY UPDATE`. Quoted names and schema-qualified calls are checked; arbitrary user-defined functions and opaque runtime behavior remain outside static proof.

---

## Canonical native persistence and deployment identity

Use a literal logical table in final Eloquent models, manifests, migrations and explicit owning Actions. For deployment-wide prefixes use Laravel's database connection configuration, not model getters that concatenate arbitrary config. The PostgreSQL application consumer demonstrates that migrations, Eloquent and query builders agree on a prefixed connection. A connection prefix does not prove distinct physical resources across independently configured connections, schemas or packages; validate deployment topology and collision freedom in consumer integration tests. Dune's current static proof is logical, not a proof of every physical database identity. Dune rejects recognized calls and captured callables to Laravel connection or grammar `setTablePrefix()`, `withoutTablePrefix()`, `setQueryGrammar()` and `setSchemaGrammar()` in scanned runtime code, including literal and statically finite retargeting method names on unresolved receivers and standalone Capsule Manager static forwarding. Recognized indirect calls resolve statically visible two-element array and class-method string callables (including optional extra keys, variable-held shapes and finite alternatives) at direct invocation, Closure::fromCallable, call_user_func/array, forward_static_call/array, array_map/filter/walk/walk_recursive/reduce/any/all/find/find_key, usort/uasort/uksort, preg_replace_callback, tap and Enumerable each/eachSpread/map/mapSpread/mapWithKeys/flatMap/filter/reject/reduce/tap/transform/pipe/first/last. Explicit named callbacks after unpacking and explicit positional callbacks before unpacking are checked. Ordinary domain callbacks and ordinary non-invoked tuples are not prohibited. Fully opaque callables, mixed or object receivers without a known durable type (except recognized retargeting names), arbitrary user-defined and second-order invokers, callbacks supplied only through unpacking, and unbounded dynamic names remain outside this proof. Do not mutate prefixes at runtime or treat prefixing as authorization. In particular, `greetings` on a connection prefixed with `shop_` and `shop_greetings` on an unprefixed connection can resolve to the exact same relation. Use a consistent deployment connection/prefix convention, and verify the physical identity of resources across connections before accepting the deployment; the PostgreSQL fixture demonstrates the alias with `to_regclass(... )::oid`. This guard does not prove immutability against arbitrary runtime configuration changes (including changing a connection prefix through `config()` and then purging or reconnecting), reflection, custom grammar behavior, connection resolver swaps, connection aliases, schema/search-path changes or database identifier truncation. Do not use those paths to change resource identities; deployment verification remains required.

### Deployment identity verification

Before approving a nontrivial connection/prefix/schema deployment, enumerate every owned logical table and the actual connections on which its writers and migrations operate. Use the same connection grammar and configuration as the application to resolve the qualified relation, after migrations. Resolve its PostgreSQL relation identity (for example, `to_regclass` and relation OID) in that connection and verify the server/database identity before comparing across connections; OIDs alone are not globally unique. Reject missing or ambiguous resolutions, distinct logical owners sharing a physical relation, and mismatches between the model, migration and query-builder targets. Repeat against cached deployment configuration and every supported configuration variant. Include identifier truncation, schema search path and independently installed packages in the integration-test scope where applicable. Do not assume a prefix or a connection name proves isolation. This is a consumer verification obligation, not a new Dune runtime dependency or a claim that a generic static checker can inspect every deployment.

### Selected resource identity policy

For deployment-wide naming, use the native Laravel connection prefix and literal logical names. For modular packages with a genuine finite set of supported table names, use the existing manifest-owned exhaustive config match, with every possible target declared and authorized. A selected value must remain stable for the deployment, including cached configuration and long-lived workers; the supported static form bounds possible names but does not prove runtime configuration immutability. Do not add a new naming resolver, arbitrary model getter, inherited writer, or runtime Dune dependency. Application and modular package PostgreSQL consumer fixtures verify both canonical forms, while the warm-cache test proves manifest revocation takes effect without clearing the analyser cache manually. This is a deliberately bounded policy; the deployment identity verification above remains mandatory where connection topology can alias resources.

### Native lifecycle

For parent/dependent integrity without foreign keys, prefer owning Actions for domain orchestration, use the same resolved connection for every step, lock the parent before dependent insertion/deletion, and keep cleanup in the transaction. Ordinary and quiet Eloquent calls from application code still belong in declared Actions or Persistence writers. Do not implement mandatory invariants solely in model events, which quiet methods bypass.

When a model's existing public native save/delete contract itself must enforce an invariant, declare that **final** model directly in the owning manifest for all and only its statically known table resources. The model must extend Laravel's native `Illuminate\Database\Eloquent\Model` directly and directly declare at least one non-static supported override containing a matching native parent call. A method that merely returns success, a static method or a trait-supplied lifecycle is not a declaration. This is not a general model-write permission: only explicit matching `parent::save()`, `parent::delete()` and `parent::performDeleteOnModel()` calls in the class's own non-static overrides qualify. Trait-injected calls never receive the privilege. Direct `performInsert()` and `performUpdate()` calls are recognized as durable mutations but are deliberately outside the supported lifecycle privilege. Model-to-model, query-builder, store and other recognized durable mutations still belong in owning Actions or Persistence; abstract model writers remain invalid. Finite configured table models must declare every possible target. Opaque or dynamically registered external macros remain outside static proof.

Prefer an Action transaction for business orchestration. A native `save()` or `delete()` override may own its narrow local invariant using the exact inline non-static callback form `$this->getConnection()->transaction(fn () => parent::save($options))` (a block closure is also supported). The callback must visibly call the matching parent method exactly once at the top level of the callback body; both effective `getConnection()` and `resolveConnection()` methods must be Laravel's native methods. A class or trait override of either method invalidates transaction confinement. The receiver and inline callback are checked, not a dynamically rebound closure or a closure handed to arbitrary code. Do not transfer general domain transactions into models, capture or return native mutation callbacks, or add raw persistence escape hatches. Manual transaction control remains Action-only. The same model method is used for ordinary and quiet Eloquent operations.

The development-time AST catalog is authoritative for the complete set of finite configured table names and for the presence of matching native parent calls. The generated production catalog is intentionally parser-free: it checks final/direct model shape, non-static locally sourced lifecycle methods, native `setTable()`, literal reflected table defaults and rejects app `getTable()` overrides. For a package's own configured getter it validates structural eligibility and table resource kind, not the getter's possible return values or parent-call body. It never instantiates a model or evaluates configuration to infer ownership at boot. Run the static gate before building or deploying; do not treat runtime catalog loading as an alternative proof.

Test event vetoes, rollback, connection identity, concurrency, nested transactions and after-commit behavior. A model writer declaration proves only the logical native mutation target, not arbitrary callback behavior, authorization, runtime resolver substitutions or business invariants; the consumer's physical deployment and behavioral proof obligations still apply.

## Shared schemas and atomicity

- **Shared schema extensions vs. write ownership:** An integration package migration may conditionally add columns to another package's table when consumer policy permits, **without granting duplicate ownership**. Cross-package callers must invoke narrow owner APIs that enforce authorization and invariants at runtime.
- **Transactions & migrations:** Database transaction methods belong in `Actions/` (`architecture.transactionOwner`), except the exact declared native model lifecycle `transaction()` form above; manual `beginTransaction`, `commit` and `rollback` remain Action-only. Schema DDL (`Schema::*`, raw `CREATE`/`ALTER`/`DROP`) belongs exclusively inside canonical `Migration` subclass files under `database/migrations/` or `Database/Migrations/` (`architecture.schemaMutation`). Root and package seeders and factories must delegate direct durable mutations to owning Actions or Persistence classes.

Next: [Architectural rules](architectural-rules.md) · [Runtime components](runtime-components.md)
