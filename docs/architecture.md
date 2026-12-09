# Architecture

Laravel gives teams tremendous freedom—which makes it easy for unrelated modules to couple tightly, mutate each other's tables unexpectedly, or scatter external SDK calls throughout domain logic. **Dune does not replace Laravel**; instead, it enforces clear structural boundaries around Laravel's native container, routing, Eloquent models, and service providers so local changes stay safe globally.

---

## Agent-first objective

Dune is **agent-first**: minimize architectural ambiguity through one canonical implementation path per responsibility, explicit ownership, deterministic discovery and mechanically verifiable rules. Laravel remains the runtime; use native Laravel mechanisms where they fit the canonical path. Do not weaken safety to accommodate arbitrary Laravel patterns or add indirection solely to satisfy a diagnostic.

The measure of a rule is whether it reduces agent decision space while preserving Laravel-native correctness and verifiable security. A required invariant that cannot be represented by the active rules must be escalated with a concrete reproduction, not bypassed. Proposed policy changes do not alter current enforcement.

## Five core design principles

1. **Make the locally obvious path the globally safe path.** Entrypoints inject explicit concrete Actions (`App\Features\Billing\Actions\IssueInvoice`) rather than reaching into the service container dynamically.
2. **Isolate cross-feature communication behind immutable contracts.** Features call each other through public `Api/` interfaces, enums, and `final readonly` DTOs—never private models, actions, or queries.
3. **Give every durable resource a single owning feature.** Every database table (`table:<name>`) and cache/filesystem store (`store:<name>`) is declared in one `feature.json` manifest with an explicit list of allowed writers.
4. **Isolate new capabilities inside new feature folders.** Add features cleanly instead of cluttering global shared infrastructure.
5. **Prove invariants statically and business logic with tests.** Rely on PHPStan level 8, AST rules, and real integration tests rather than suppressions or runtime guesswork.

---

## Directory and layer responsibilities

```text
app/ (or src/)
├── Platform/             # Generic feature loader & Artisan cache commands (scaffolded)
├── Features/<Feature>/
│   ├── feature.json      # Manifest: schema, name, owns, extensions
│   ├── Api/              # Public immutable DTOs, contracts, enums
│   ├── Actions/          # Final readonly use-cases (own domain transactions)
│   ├── Persistence/      # Concrete repository/store/table write helpers
│   ├── Queries/          # Read-only queries (must never mutate durable state)
│   ├── Models/           # Final Eloquent models; declared native lifecycle if required
│   ├── EntryPoints/      # HTTP controllers, Jobs, Console commands, Livewire/Filament
│   ├── Routes/           # Feature web/api route groups and console.php schedules
│   ├── Extensions/       # Concrete extensions registered in feature.json
│   └── Config/           # Optional feature-owned config files (env() permitted)
├── Shared/Contracts/     # Cross-cutting pure contracts & Data values
└── Host/ (and Drivers/)  # External SDKs, HTTP clients, filesystem, OS process adapters
```

| Layer | What belongs here | What is forbidden |
| --- | --- | --- |
| **Platform** | Generic module discovery, extension registry, `platform:cache` / `platform:clear` | Importing any concrete `Features\*`, `Host\*`, or `Drivers\*` type |
| **Api / Shared Contracts / Data** | Interfaces, enums, `final readonly` value objects using primitives & immutable dates | Mutable PHP/Carbon types (`DateTime`, `Carbon`, `stdClass`), `Illuminate\*` types, traits |
| **Actions** | Concrete `final readonly` orchestration classes; `DB::transaction()` boundaries | Resolving dependencies via `app()`/`resolve()`/`Container`, narrative comments |
| **Persistence** | Explicit writes to declared `table:*` / `store:*` resources | Calling foreign feature resources or bypassing declared writers |
| **Models** | `final` Eloquent models declaring literal `$table` (or finite config `match` in packages), relationships, casts; explicitly declared native parent lifecycle and inline same-connection local transaction only when needed | Mutating `$table`, overriding `setTable()`, `getTouchedRelations`/`setTouchedRelations`/`touches`/`touchOwners`/`$touches`, mass-mutating `$guarded = []` (in apps) |
| **EntryPoints** | Request validation, authorization, invoking Actions/Queries, HTTP/UI response mapping | Direct durable writes or transaction orchestration outside Actions |
| **Host / Drivers** | Third-party SDKs, HTTP clients, `Filesystem`, `Process`, native `exec`/backticks | Importing feature internals; direct `Drivers\` usage outside canonical `*ServiceProvider.php` |

---

## Boundaries of static proof

Static analysis is intentionally **conservative**—if Dune cannot prove a write target statically, it fails closed rather than guessing. At the same time, static architecture checks do **not** prove domain semantics such as user authorization policies, race conditions under concurrency, idempotency keys, or payment gateway behavior. Always pair Dune's static gates with real integration and feature tests.

See also: [Architectural rules](architectural-rules.md) · [Resource ownership](resource-ownership.md) · [Runtime components](runtime-components.md)
