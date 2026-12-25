# Agent Guidance and Boost Integration

Dune ships and manages its own AI coding agent resources independently under `resources/boost/`, following the official Boost discovery layout:

- **`resources/boost/guidelines/core.blade.php`** — compact startup instructions (`<!-- dune:guidelines:start -->` ... `<!-- dune:guidelines:end -->`) telling coding assistants to run `vendor/bin/dune install`, `vendor/bin/dune rules`, `vendor/bin/dune inventory`, `vendor/bin/dune doctor`, and `vendor/bin/dune ci` after the full adoption sequence. The content is static, so this package file is the single source: Boost renders it into `<laravel-boost-guidelines>`, and the markers let Dune verify exactly one canonical copy without a second `.ai/guidelines/` copy.
- **`resources/boost/skills/dune-development/SKILL.md`** — structured workflow covering post-require repository classification, scaffolding, hard invariants, and quality gates.
- **`resources/boost/skills/dune-development/references/`** — reference manuals for Laravel-native implementation policy (`laravel-native-first.md`), post-require bootstrapping and hard-cutover migration (`bootstrap-and-conversion.md`), rule fixes and independent source comment review (`rules-and-remediation.md`), and verification, caching, and distributed CI (`verification-and-ci.md`).

Neither Laravel Boost nor a bootable Artisan application is required to publish these assets. Composer require alone does not publish them. Before the first `dune install`, humans and agents should read the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) directly from the installed package under `vendor/aiarmada/dune/resources/boost/skills/dune-development/references/`; after install, follow the published copy.

---

## Native publishing via `dune install` and `dune sync`

Without Laravel Boost, running `vendor/bin/dune install` or `vendor/bin/dune sync` natively manages:

1. A marker-bounded Dune section inside `AGENTS.md` (preserving all project instructions outside `<!-- dune:guidelines:start -->` / `<!-- dune:guidelines:end -->`).
2. The Codex-compatible skill directory `.agents/skills/dune-development/` (`SKILL.md` and `references/*.md`), leaving unrelated skills untouched.

Preview planned edits at any time with `vendor/bin/dune sync --dry-run` and commit the published agent resources alongside `.dune/*`. `dune doctor`, `dune check`, and `vendor/bin/dune ci` automatically fail if managed agent guidelines or skill files are missing, stale, or duplicated. With Laravel Boost present, guideline files follow the single-writer contract below instead; skill files stay Dune-managed in both modes.

### Additional agent destinations

Codex (`AGENTS.md` and `.agents/skills/dune-development/`) is always installed. To publish to additional coding agents, add their keys to `extra.dune.agents` in your root `composer.json` (or list supported agents in `boost.json` `"agents"`):

```json
{
  "extra": {
    "dune": {
      "agents": ["claude_code", "cursor", "copilot"]
    }
  }
}
```

Supported keys:
- **`claude_code`** — manages a marker-bounded section in `CLAUDE.md` plus `.claude/skills/dune-development/`.
- **`cursor`** — manages `.cursor/skills/dune-development/`.
- **`copilot`** — manages `.github/skills/dune-development/`.

Other agent names in `boost.json` are left to Laravel Boost. When Boost manages guideline files, these keys still select Dune-managed skill directories; `AGENTS.md`/`CLAUDE.md` guideline content is then Boost-written (see the single-writer contract below).

### Safety guarantees and cleanup

Dune enforces strict ownership boundaries on agent resources and fails closed before modifying any files:

- **No unowned files:** Reserved `dune-development/` and `dune-development/references/` directories must contain only canonical Dune files (`SKILL.md` and canonical `references/*.md`). Any unexpected file aborts the run without touching consumer data.
- **No symlinks on managed destinations:** Selected or mandatory guideline/skill destinations (and all parent directories) must be real regular files/directories, never symlinks. Unselected consumer-owned symlinks (for example, `CLAUDE.md -> AGENTS.md` when `claude_code` is not enabled) are ignored cleanly.
- **Strict JSON types:** `extra.dune.agents` and `boost.json` `"agents"` must be JSON arrays of nonempty strings (never `null`, scalars, or objects).
- **Clean deselection removal:** Removing an optional agent from both `composer.json` (`extra.dune.agents`) and `boost.json` and running `vendor/bin/dune sync` strips only Dune's marker-bounded block from `CLAUDE.md` (deleting `CLAUDE.md` only if nothing else remains) and removes obsolete `SKILL.md`, `references/*.md`, empty `references/`, and empty `dune-development/` directories.

---

## Optional Laravel Boost integration

If your repository also installs [Laravel Boost](https://github.com/laravel/boost) to supply Laravel ecosystem guidelines and optional MCP tooling, preconfigure `boost.json` with the intended agents and package selection:

```json
{
  "agents": ["codex"],
  "guidelines": true,
  "skills": ["dune-development"],
  "packages": ["aiarmada/dune"],
  "cloud": false
}
```

Then publish Boost and immediately reconcile with Dune:

```sh
APP_ENV=local APP_DEBUG=true php artisan boost:install --guidelines --skills --no-interaction
vendor/bin/dune sync
vendor/bin/dune doctor
```

Boost is the **single writer** for guideline files whenever it is detected — a `boost.json` file, `laravel/boost` in the root `require`/`require-dev`, or an `.ai/guidelines/` directory (unless `boost.json` sets `"guidelines": false`) — so `php artisan boost:update` can never duplicate or shift Dune's block into drift:

- Boost discovers Dune's static guidelines from the package `resources/boost/guidelines/core.blade.php` for direct dependencies selected in `boost.json` `"packages"`; no project `.ai/guidelines/` copy is managed, keeping one source of truth.
- Destinations follow Boost's native defaults (verified against Boost v2.11.1), deduplicated by path: every Boost agent (`codex`, `cursor`, `copilot`, `junie`, `opencode`, `zed`, and the rest) writes `AGENTS.md`, except Claude Code, which writes `CLAUDE.md` only if that file already exists and `AGENTS.md` otherwise. Dune never forces a `CLAUDE.md` into existence. Unknown agents and explicit `guidelines_path` overrides in `config/boost.php` or cached configuration are reported as unresolved rather than accepting a historical default destination. Dune does not execute application configuration or service providers; dynamic configuration outside these files is not resolved.
- `dune sync` never writes inside `<laravel-boost-guidelines>` — unconditionally, including when an agent is deselected and when `"guidelines": false` leaves an existing Boost block in place — and never creates a guideline file Boost has not written. It removes stale standalone `dune:guidelines` blocks outside Boost only after all selected destinations have canonical publication. Until then it preserves existing guideline files. With guidelines disabled, native publishing resumes outside Boost blocks that contain no Dune instructions; a retained Boost-owned Dune block is an ownership conflict and must be removed by its owner or Boost must be re-enabled before verification can pass.
- `dune check`/`doctor` require current `boost.json`, an explicit `aiarmada/dune` package selection, nonempty resolvable agents, and exactly one canonical Dune block in each selected destination (normalized for Boost formatting). Historical publication in another file does not satisfy the current configuration; no standalone duplicates may remain. Sections Boost adds, removes, or reorders around Dune's block do not drift.
- Run `vendor/bin/dune sync && vendor/bin/dune doctor` after every `php artisan boost:install` or `php artisan boost:update` to clear any legacy standalone block; afterwards `boost:update` alone keeps `dune check` clean (the real-Boost consumer fixture in `tests/boost-consumer.sh` asserts exactly this, across codex/claude_code/cursor/copilot).

Dune never invokes Artisan or edits `boost.json`. During a clean cutover, delete any old hand-copied generic Dune instruction files separately, ensure `aiarmada/dune` is selected in `boost.json` `"packages"`, and if you later uninstall Boost, remove its generated blocks/config and run `vendor/bin/dune sync` to restore native sections.

---

## Agent context and verification

Keep startup guidance focused on decisions agents need early. Put detailed procedures in linked references and include the space needed for complete instructions. Dune publishes the full resource contents. Use `vendor/bin/dune rules` and `coverage` to inspect rules and limitations; `vendor/bin/dune ci` runs the mandatory checks, including PHPStan Level 8. Keep credentials out of agent files and verification evidence.
