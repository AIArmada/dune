# Laravel-Native First

Default to Laravel's native APIs and idioms. Introduce a custom helper, abstraction, or package only when Laravel lacks an equivalent or cannot express an application or package invariant.

- Confirm the API against the installed Laravel major version before relying on it; never assume signatures or behavior from another major release.
- Do not reimplement Laravel facilities with plain PHP, raw PDO, manual routing, session, or auth handling, or bespoke registries.
- Keep wrappers thin: delegate to Laravel and add only application semantics.
- If a non-native path is genuinely required, state the missing native capability in the change description rather than excusing it in a code comment.
- Preserve native behavior and verify it with tests instead of rewriting valid Laravel just to satisfy a diagnostic.
