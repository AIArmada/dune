# Architecture

Dune governs Laravel's native container, routing, Eloquent and lifecycle; it does not replace them.

## Design laws

1. Make the locally obvious change globally correct: inject concrete owning actions.
2. Cross-feature dependencies use public immutable APIs, not private internals.
3. Each durable resource has one feature owner and explicit concrete writers.
4. Add isolated features rather than edit unrelated shared infrastructure.
5. Enforce provable invariants mechanically; prove business behavior with tests, not suppressions.

## Layers

| Layer | Responsibility |
| --- | --- |
| Platform | Generic discovery/lifecycle, independent of features |
| Features | Owned manifests, Actions, Models, Queries, Persistence, Api, EntryPoints, Routes, optional Extensions and Config |
| Shared/Contracts and Data | Immutable boundary contracts and values |
| Host (app), Host/Drivers (package) | External SDK, HTTP, OS adapters behind contracts; no feature dependencies |
| EntryPoints | Validate, authorize and delegate HTTP, jobs, console, Livewire and Filament work |

Domain actions are final readonly and own transactions. Persistence implements explicit writes; models describe state and relationships. UI framework actions belong at entrypoints. Do not hide mutations in model hooks or inherited save/delete overrides. Focused packages need not introduce a modular platform. See [ownership](resource-ownership.md), [runtime](runtime-components.md) and [rules](architectural-rules.md).

Dune is conservative static enforcement, not a proof of all runtime behavior. Authorization, concurrency, rollback, idempotency and business semantics need consumer tests.
