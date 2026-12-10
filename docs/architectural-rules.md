# Architectural Rules

Dune enforces structural boundaries through AST checks (`vendor/bin/dune architecture`) and custom PHPStan rules (`vendor/bin/dune analyse`). Run `vendor/bin/dune rules` in any project to view the active rule catalogue, or `vendor/bin/dune coverage` to inspect the machine-readable [rule coverage registry](../resources/rule-coverage.json) with full enforcement evidence and known limitations.

---

## Rule directory

### Structure, autoloading, and manifests

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `development-only` | `aiarmada/dune` placed outside root `require-dev` (or present transitively in `composer.lock`), or any `AIArmada\Dune\*` reference in runtime/auxiliary files | Move `aiarmada/dune` to `require-dev` and remove all `AIArmada\Dune\*` imports from production code, config, routes, bootstrap, and database files. |
| `namespace-path` | Declared class/interface/trait/enum FQCN does not match its Composer PSR-4 prefix and file path | Rename or relocate the file or namespace to match PSR-4 conventions. |
| `manifest` | Invalid `feature.json` (unknown/duplicate keys, non-concrete or invalid writer, unknown extension), or reference to undeclared feature | Validate feature identity, resource declarations and explicit exports. Native Laravel providers do not require generated module bases or prescribed boot bodies. |
| `feature-private` | Importing or referencing another feature outside `Features\<Owner>\Api\*` or an explicit export, auxiliary files touching private feature classes, or app features importing root namespaces outside `Features\|Platform\|Shared\|Host` | Use the owning feature's `Api/` or exact exported PHP class file; register feature modules via `PlatformServiceProvider`, and migrate legacy app classes into owning features or `Shared/`. |
| `package-host` | Package production code imports host application classes | Depend on public package contracts and let the native Laravel host perform composition. |

### Models and routing

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |

### Hygiene, code safety, and verification maps

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `no-suppression` | `@phpstan-ignore`, `@psalm-suppress`, `phpcs:ignore`, `phpcs:disable`, `@skip`, `@incomplete`, PHPUnit `markTestSkipped()`/`markTestIncomplete()`, or Pest `->only()`, `->skip*()`, `->todo()` | Fix the underlying diagnostic or test setup instead of hiding it. |
| `feature-map` | Missing/malformed `verify/feature-map/*.md` structure, empty sections, HTML-comment-only content, unclosed top-level code fences, missing `Preconditions:` + instructions, or symlinks | Include all four required H2 headings cleanly; see [Testing and CI](testing-and-ci.md). |

### PHPStan ownership, schema, and SQL rules

Native transaction placement is not an architecture rule. Preserve atomicity, actual connection identity and rollback behavior; writes inside transactions are still analyzed.

| Identifier | What triggers it | How to fix it |
| --- | --- | --- |
| `architecture.writeOwner` | Durable write from an undeclared/foreign class, unresolved/retargeted target (`from`/`setQuery`/`setModel`/`setTable`/`setTouchedRelations`/`withGlobalScope`/`getQuery()->from()`), unsafe conditional callback (`when`/`unless`/`tap`/`pipe`), `BelongsToMany` pivot create/save, mutable/non-final/`$touches` model, recognized live connection/grammar prefix retargeting (`setTablePrefix()`, `withoutTablePrefix()`, `setQueryGrammar()`, `setSchemaGrammar()`) calls/captures, `flush`/`clear`/`flushLocks`/`flushdb`/`flushall`, mutating SQL masquerading as read, recognized indirect durable callable invocation/capture, or direct PDO call | Execute general mutations in a declared `Actions/` or `Persistence/` owner; declared final lifecycle models may invoke only matching native parent methods on their own tables. Use explicit owned models, chained literal `DB::table('...')`, named `Cache::store('...')`, or known `Storage::disk('...')` targets. For known targets use `dune inventory <resource>` to find the existing owning feature, manifest and writer; delegate foreign writes through the owning public API. See [Resource ownership](resource-ownership.md). |
| `architecture.schemaMutation` | `Schema::*` / `SchemaBuilder` mutations or raw DDL SQL outside canonical `Migration` subclass files in `database/migrations/` or `Database/Migrations/` | Move schema changes into standard `extends Illuminate\Database\Migrations\Migration` migration files. |
| `architecture.rawSql` | Non-constant SQL string or expression passed to raw SQL methods, `*Raw()` calls, `rawValue()`, `selectExpression()`, `fromQuery()`, or `new Expression(...)` | Use a static constant SQL template and pass all variable data via parameter bindings. |

---

## Investigating diagnostics cleanly

Static checks often report every reference to a misplaced class or helper separately. Avoid editing blindly:

1. **Group findings by root cause** rather than patching symptoms one line at a time.
2. **Inspect the actual call site** to confirm whether you need an `Api/` boundary, a declared resource owner, or a native Laravel dependency.
3. **Never add suppressions or ad-hoc waivers.** If you believe a core Dune rule is firing falsely on a valid framework construct, isolate it into a minimal positive and negative fixture and report or fix it upstream.
