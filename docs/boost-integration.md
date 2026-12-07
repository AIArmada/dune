# Agent guidance and Boost integration

Dune owns its architecture context independently of Laravel Boost. The canonical guideline and skill are stored in `resources/boost`, the official Boost discovery layout. There is no Boost dependency and no Artisan requirement for native publishing.

## Native installation

Run `vendor/bin/dune install` (or `sync`). Dune manages a marked section in `AGENTS.md` and the reserved `.agents/skills/dune-development/SKILL.md` file. Existing consumer instructions outside the marked section and unrelated skills are preserved. Preview with `sync --dry-run`; commit the generated resources. Doctor, check and CI detect missing, stale or duplicated managed guidance.

For additional agent destinations, set `extra.dune.agents` in the root Composer manifest to a list of `claude_code`, `cursor` and/or `copilot`. Codex-compatible AGENTS.md and .agents/skills are always installed. Claude Code also receives CLAUDE.md. Dune recognizes supported agents selected in boost.json; deselect an additional agent in both configurations and run Dune sync to remove its reserved Dune skill and marked guideline section while preserving consumer content. The reserved skill directory must contain only the canonical SKILL.md; conflicting content fails closed. Deselecting removes empty reserved directories as well. Unselected consumer-owned symlinks are ignored; selected and mandatory destinations must be regular files under real directories. Agent selections must be JSON arrays of strings, not null or objects. Boost-only agent names are left to Boost.

## Optional Boost

Install Laravel Boost in the consumer's development dependencies, then select Dune's package resources, desired agents and dune-development skill in Boost configuration.

```sh
php artisan boost:install --guidelines --skills --no-interaction
vendor/bin/dune sync
vendor/bin/dune doctor
```

Run Dune sync after Boost install/update. Boost discovers the same canonical resources and supplies its Laravel ecosystem context and optional MCP tooling. Dune prefers its marked section inside the Boost guideline block when present and removes redundant Dune-marked sections, preserving other instructions. The same reserved skill destination contains the canonical skill; do not customize it. If Boost does not publish Dune, native publishing fills the gap. Dune never invokes Artisan or modifies Boost configuration. Do not configure custom Boost output paths for Dune resources; the supported default destinations are used. When removing Boost, remove its generated blocks/configuration as appropriate and run Dune sync to restore native context.

Remove superseded generic Dune instruction files during a clean cutover; preserve project-specific policy separately. No compatibility copies are maintained.

Use dune rules and dune coverage for exact mechanical enforcement. Agent guidance is not evidence; run architecture, check and tests. Do not put secrets into agent resources or verification evidence.
