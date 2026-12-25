# Architectural Rules

Dune enforces structural boundaries through AST checks (`vendor/bin/dune architecture`) and native PHPStan Level 8 and custom ownership rules (`vendor/bin/dune analyse`). Run `vendor/bin/dune rules` in any project to view the active rule catalogue, or `vendor/bin/dune coverage` to inspect the machine-readable [rule coverage registry](../resources/rule-coverage.json) with full enforcement evidence and known limitations.

---

## Rule directory

### Structure, autoloading, and manifests

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `development-only` | `aiarmada/dune` placed outside root `require-dev` (or present transitively in `composer.lock`), or any `AIArmada\Dune\*` reference in runtime/auxiliary files | Move `aiarmada/dune` to `require-dev` and remove all `AIArmada\Dune\*` imports from production code, config, routes, bootstrap, and database files. |
| `namespace-path` | Declared class/interface/trait/enum FQCN does not match its Composer PSR-4 prefix and file path | Rename or relocate the file or namespace to match PSR-4 conventions. |
| `manifest` | Invalid feature metadata, duplicate resource ownership, unknown keys or invalid public exports | Correct the existing manifest using a unique resource list and exact public exports. |
| `feature-private` | A reference to another feature's private class without an intentional public export | Use the owner's existing public API or intentional explicit export. Preserve native Laravel types. |
| `architecture.dependency.unknown` | Local dependency context cannot be proven. Explicitly suggested packages with a unique local class declaration can resolve compile-time class imports and literal arguments directly protected by an exact native `class_exists`, `interface_exists`, `trait_exists` or `enum_exists` early-return guard whose function matches the declaration kind (including `class_exists` for enums). A function import from the global namespace is valid evidence; a namespaced fallback call without such a binding remains unresolved even if no override is found in the current source. Direct resolved literal class/interface/enum names on the right of instanceof and class names in catch clauses are non-loading type operands; the same unique suggested-package identity and feature boundaries still apply. No proof transfers to another occurrence, signature, guard, class string, or executable use. Exact native existence-call literal operands, matching positive ternary literals, strict identity comparisons, match conditions and keys of immediately indexed literal arrays also resolve the same declared dependency identity. Arbitrary assignments, lookup on an object or variable-held array, match values, loose comparisons and loading consumers receive no such proof. Direct named or nullable private method signature types in a final named class without inheritance, interfaces, traits or attributes also identify a non-loading type declaration; constructors, magic methods, public/protected signatures, closures, unions/intersections and executable occurrences remain unresolved. This does not certify invocation, reflection or container behavior. Other executable references remain independently checked. | Verify actual Composer installation; do not guess an owner or rename valid namespaces. |
| `package-host` | Package production code imports host application classes | Depend on public package contracts and let the native Laravel host perform composition. |

### Hygiene, code safety, and verification maps

| Rule ID | What triggers it | How to fix it |
| --- | --- | --- |
| `no-suppression` | `@phpstan-ignore`, `@psalm-suppress`, `phpcs:ignore`, `phpcs:disable`, `@skip`, `@incomplete`, PHPUnit `markTestSkipped()`/`markTestIncomplete()`, or Pest `->only()`, `->skip*()`, `->todo()` | Fix the underlying diagnostic or test setup instead of hiding it. |
| `feature-map` | Missing/malformed `verify/feature-map/*.md` structure, empty sections, HTML-comment-only content, unclosed top-level code fences, missing `Preconditions:` + instructions, or symlinks | Include all four required H2 headings cleanly; see [Testing and CI](testing-and-ci.md). |

### PHPStan ownership evidence and schema rules

Native transaction placement is not an architecture rule. Preserve atomicity, actual connection identity and rollback behavior; writes inside transactions are still analyzed.

| Identifier | What triggers it | How to fix it |
| --- | --- | --- |
| `architecture.writeOwner` | Confirmed foreign durable mutation of a known declared resource | Use the existing owner's public entry surface; preserve authorization, connection and transaction behavior. |
| `architecture.schemaMutation` | `Schema::*` / `SchemaBuilder` mutations or raw DDL SQL outside canonical `Migration` subclass files in `database/migrations/` or `Database/Migrations/` | Move schema changes into standard `extends Illuminate\Database\Migrations\Migration` migration files. |
| `architecture.writeOwner.unknown` | A recognized mutation or full SQL execution has unresolved target or caller evidence; direct Redis `save`/`exec` on recognized Redis receivers are unresolved store operations; the finding `reason` names the missing proof (`unsupported_operation`, `unresolved_connection`, `unconfirmed_target`, `unresolved_resource`, `unresolved_model_table`, `undeclared_resource`, `unresolved_caller`) | Verify actual behavior and ownership in focused consumer tests; unknown is not a violation or verified safety. |

---

## Investigating diagnostics cleanly

Static checks often report every reference to a misplaced class or helper separately. Avoid editing blindly:

1. **Group findings by root cause** rather than patching symptoms one line at a time.
2. **Inspect the actual call site** to confirm whether you need an `Api/` boundary, a declared resource owner, or a native Laravel dependency.
3. **Never add suppressions or ad-hoc waivers beyond the managed `missingType.generics` exception.** If you believe a core Dune rule is firing falsely on a valid framework construct, isolate it into a minimal positive and negative fixture and report or fix it upstream.

Case-variant local namespace prefixes remain unresolved instead of escaping local dependency checks; matching private feature boundaries still apply.

Positive ternary and inert comparison, match and inline-array key proofs are withheld in files with detected unresolved dynamic class construction, static access, callable or container consumers; arbitrary data flow remains outside proof.
