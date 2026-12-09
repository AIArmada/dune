# Architectural Rules

Dune enforces structural boundaries through AST checks (`vendor/bin/dune architecture`) and custom PHPStan rules (`vendor/bin/dune analyse`). Run `vendor/bin/dune rules` in any project to view the active rule catalogue, or `vendor/bin/dune coverage` to inspect the machine-readable [rule coverage registry](../resources/rule-coverage.json) with full enforcement evidence and known limitations.

---

## Rule directory

### Structure, autoloading, and manifests

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `development-only` | `aiarmada/dune` placed outside root `require-dev` (or present transitively in `composer.lock`), or any `AIArmada\Dune\*` reference in runtime/auxiliary files | Move `aiarmada/dune` to `require-dev` and remove all `AIArmada\Dune\*` imports from production code, config, routes, bootstrap, and database files. |
| `strict-types` | Missing `declare(strict_types=1);` in production source or auxiliary PHP files (`config/`, `routes/`, `bootstrap/`, `database/`) | Add `declare(strict_types=1);` at the top of the file. |
| `namespace-path` | Declared class/interface/trait/enum FQCN does not match its Composer PSR-4 prefix and file path | Rename or relocate the file or namespace to match PSR-4 conventions. |
| `manifest` | Invalid `feature.json` (unknown/duplicate keys, non-concrete or invalid Action/Persistence/native lifecycle model writer, unknown extension), missing `FeatureServiceProvider`/`FeatureModule` base, or overridden app `boot()` missing `parent::boot()` as its first statement | Restrict top-level keys to `schema` (`1`), `name`, `owns`, `extensions`; register concrete local writers (a final model may declare only its own native lifecycle tables); call `parent::boot();` first when overriding app module `boot()`. |
| `feature-private` | Importing or referencing another feature outside `Features\<Owner>\Api\*`, auxiliary files touching non-`Api` feature classes, or app features importing root namespaces outside `Features\|Platform\|Shared\|Host` | Expose immutable contracts in the owning feature's `Api/` directory, register feature modules via `PlatformServiceProvider`, and migrate legacy app classes into owning features or `Shared/`. |
| `layer-direction` | `Platform`/`Host`/`Drivers`/`Shared`/`Contracts`/`Data` depending on features; features/Shared importing concrete adapters; cross-package `Host\`/`Drivers\` or package `Drivers\` imported outside canonical top-level `*ServiceProvider.php` / `Providers/*ServiceProvider.php`; external SDKs, `Http`, `Process`, `Filesystem`, or native process calls outside `Host`/`Drivers` | Introduce a pure contract in `Shared/` or `Contracts/`, move vendor SDKs and OS/HTTP/filesystem drivers into `Host/` (apps) or `Host/`/`Drivers/` (packages), and bind concrete drivers only inside canonical service providers. |
| `package-host` | Package runtime or auxiliary code importing `App\*` or mutating host-global settings (`Model::unguard`, `shouldBeStrict`, `preventLazyLoading`, `preventSilentlyDiscardingAttributes`, `preventAccessingMissingAttributes`, `prohibitDestructiveCommands`, `Date::use`) | Remove all `App\*` references and global mutations; expose package contracts and events instead. |

### Type shapes, models, and routing

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `api-shape` | Boundary type under `Features/*/Api/`, `Shared/Contracts/`, `Contracts/`, or `Data/` is a trait or non-`final readonly` class | Convert public boundary types to `interface`, `enum`, or `final readonly class`. |
| `api-leak` | Public boundary contract exposes `DateTime`/`Carbon`/`stdClass`/`ArrayObject`/`SplObjectStorage`/`WeakMap`, framework types (`Illuminate\*`, PSR-7 HTTP messages, Symfony HttpFoundation), external SDKs, or internal feature types | Use primitives, `DateTimeImmutable`/`CarbonImmutable`, or public boundary DTOs/interfaces. |
| `action-shape` | Concrete class in `Actions/` is not `final readonly` | Mark all concrete actions `final readonly class` and inject collaborators via `__construct()`. |
| `model-table` | Concrete Eloquent model (or `Models/` subclass with an unresolved external base) lacks a literal owned `$table`, overrides `setTable()`, overrides `getTable()` in an app, or uses an invalid package `getTable()` | Set `protected $table = 'owned_table';` (`final` class) and remove table overrides; modular packages may use a finite exhaustive `match (config(...))` getter when every arm (plus fallback) is owned and declared in `feature.json`. Note that PHPStan `architecture.writeOwner` also rejects non-`final` models and `$touches` / `getTouchedRelations` / `setTouchedRelations` / `touches` / `touchOwners` mutations. |
| `route-group` | HTTP route outside `Features/<Name>/Routes/*.php`, outside a same-file closure group declaring valid `middleware`, `prefix` (`/` allowed), and `name`/`as` (array groups require `'as'`), or stripped to empty effective middleware via `withoutMiddleware` / `excluded_middleware` / overwrites | Register feature routes inside closure groups declaring valid nonempty effective `middleware`, `prefix`, and `name`/`as`; keep valid middleware intact (effective attribute is evaluated after fluent overwrites and array string-key overwrites; `withoutMiddleware(Foo::class)` strips `'Foo:arg'`, while `withoutMiddleware('Foo:other')` keeps `'Foo:live'`). Put commands and schedules in `Routes/console.php`. |

### Hygiene, code safety, and verification maps

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `banned-footgun` | `env()` outside canonical config; `app()`/`resolve()`/`Container` resolution in `Actions/` (local same-namespace helper functions are allowed); `sleep`/`Sleep`/`dd`/`dump`/`ray`/`var_dump`/`class_alias`; empty `$guarded = []` on app models; `Model::unguard`/`unguarded` on resolved models (including aliases, `self`, `static`, `parent`) | Move `env()` into config files; inject dependencies explicitly; queue delayed work instead of sleeping; set explicit `$fillable`/`$guarded`; delete compatibility aliases. |
| `no-suppression` | `@phpstan-ignore`, `@psalm-suppress`, `phpcs:ignore`, `phpcs:disable`, `@skip`, `@incomplete`, PHPUnit `markTestSkipped()`/`markTestIncomplete()`, or Pest `->only()`, `->skip*()`, `->todo()` | Fix the underlying diagnostic or test setup instead of hiding it. |
| `comment-hygiene` | Narrative inline or docblock comments inside source files (license/SPDX headers, standard PHPDoc/PHPStan tags, `prettier-ignore`, GitHub/RFC URLs, and public boundary docblocks remain allowed) | Express intent through clear names, strict types, PHPDoc tags, and behavioral tests. |
| `feature-map` | Missing/malformed `verify/feature-map/*.md` structure, empty sections, HTML-comment-only content, unclosed top-level code fences, missing `Preconditions:` + instructions, or symlinks | Include all four required H2 headings cleanly; see [Testing and CI](testing-and-ci.md). |

### PHPStan ownership, transactions, schema, and SQL rules

| Identifier | What triggers it | How to fix it |
| --- | --- | --- |
| `architecture.writeOwner` | Durable write from an undeclared/foreign class, unresolved/retargeted target (`from`/`setQuery`/`setModel`/`setTable`/`setTouchedRelations`/`withGlobalScope`/`getQuery()->from()`), unsafe conditional callback (`when`/`unless`/`tap`/`pipe`), `BelongsToMany` pivot create/save, mutable/non-final/`$touches` model, recognized live connection/grammar prefix retargeting (`setTablePrefix()`, `withoutTablePrefix()`, `setQueryGrammar()`, `setSchemaGrammar()`) calls/captures, `flush`/`clear`/`flushLocks`/`flushdb`/`flushall`, mutating SQL masquerading as read, recognized indirect durable callable invocation/capture, or direct PDO call | Execute general mutations in a declared `Actions/` or `Persistence/` owner; declared final lifecycle models may invoke only matching native parent methods on their own tables. Use explicit owned models, chained literal `DB::table('...')`, named `Cache::store('...')`, or known `Storage::disk('...')` targets. For known targets use `dune inventory <resource>` to find the existing owning feature, manifest and writer; delegate foreign writes through the owning public API. See [Resource ownership](resource-ownership.md). |
| `architecture.transactionOwner` | Database transaction outside `Actions/` or the exact declared native same-model lifecycle `transaction()` form | Move domain transaction boundaries into owning `Actions/`; only a declared final model's native save/delete override may use a same-connection inline native lifecycle callback. Manual transaction control remains Action-only. |
| `architecture.schemaMutation` | `Schema::*` / `SchemaBuilder` mutations or raw DDL SQL outside canonical `Migration` subclass files in `database/migrations/` or `Database/Migrations/` | Move schema changes into standard `extends Illuminate\Database\Migrations\Migration` migration files. |
| `architecture.rawSql` | Non-constant SQL string or expression passed to raw SQL methods, `*Raw()` calls, `rawValue()`, `selectExpression()`, `fromQuery()`, or `new Expression(...)` | Use a static constant SQL template and pass all variable data via parameter bindings. |

---

## Investigating diagnostics cleanly

Static checks often report every reference to a misplaced class or helper separately. Avoid editing blindly:

1. **Group findings by root cause** rather than patching symptoms one line at a time.
2. **Inspect the actual call site** to confirm whether you need an `Api/` boundary, an owning Action, or a `Host/`/`Drivers/` contract.
3. **Never add suppressions or ad-hoc waivers.** If you believe a core Dune rule is firing falsely on a valid framework construct, isolate it into a minimal positive and negative fixture and report or fix it upstream.
