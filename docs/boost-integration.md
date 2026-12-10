# Agent Guidance and Boost Integration

Dune ships and manages its own AI coding agent resources independently under `resources/boost/`, following the official Boost discovery layout:

- **`resources/boost/guidelines/core.blade.php`** — compact startup instructions (`<!-- dune:guidelines:start -->` ... `<!-- dune:guidelines:end -->`) telling coding assistants to run `vendor/bin/dune install`, `vendor/bin/dune rules`, `vendor/bin/dune inventory`, `vendor/bin/dune doctor`, and `vendor/bin/dune ci` after the full adoption sequence.
- **`resources/boost/skills/dune-development/SKILL.md`** — structured workflow covering post-require repository classification, scaffolding, hard invariants, and quality gates.
- **`resources/boost/skills/dune-development/references/`** — reference manuals for post-require bootstrapping and hard-cutover migration (`bootstrap-and-conversion.md`), rule fixes and independent source comment review (`rules-and-remediation.md`), and verification, caching, and distributed CI (`verification-and-ci.md`).

Neither Laravel Boost nor a bootable Artisan application is required to publish these assets. Composer require alone does not publish them. Before the first `dune install`, humans and agents should read the [canonical bootstrap and conversion protocol](../resources/boost/skills/dune-development/references/bootstrap-and-conversion.md) directly from the installed package under `vendor/aiarmada/dune/resources/boost/skills/dune-development/references/`; after install, follow the published copy.

---

## Native publishing via `dune install` and `dune sync`

Running `vendor/bin/dune install` or `vendor/bin/dune sync` natively manages:

1. A marker-bounded Dune section inside `AGENTS.md` (preserving all project instructions outside `<!-- dune:guidelines:start -->` / `<!-- dune:guidelines:end -->`).
2. The Codex-compatible skill directory `.agents/skills/dune-development/` (`SKILL.md` and `references/*.md`), leaving unrelated skills untouched.

Preview planned edits at any time with `vendor/bin/dune sync --dry-run` and commit the published agent resources alongside `.dune/*`. `dune doctor`, `dune check`, and `vendor/bin/dune ci` automatically fail if managed agent guidelines or skill files are missing, stale, or duplicated.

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

Other agent names in `boost.json` are left to Laravel Boost.

### Safety guarantees and cleanup

Dune enforces strict ownership boundaries on agent resources and fails closed before modifying any files:

- **No unowned files:** Reserved `dune-development/` and `dune-development/references/` directories must contain only canonical Dune files (`SKILL.md` and canonical `references/*.md`). Any unexpected file aborts the run without touching consumer data.
- **No symlinks on managed destinations:** Selected or mandatory guideline/skill destinations (and all parent directories) must be real regular files/directories, never symlinks. Unselected consumer-owned symlinks (for example, `CLAUDE.md -> AGENTS.md` when `claude_code` is not enabled) are ignored cleanly.
- **Strict JSON types:** `extra.dune.agents` and `boost.json` `"agents"` must be JSON arrays of nonempty strings (never `null`, scalars, or objects).
- **Clean deselection removal:** Removing an optional agent from both `composer.json` (`extra.dune.agents`) and `boost.json` and running `vendor/bin/dune sync` strips only Dune's marker-bounded block from `CLAUDE.md` (deleting `CLAUDE.md` only if nothing else remains) and removes obsolete `SKILL.md`, `references/*.md`, empty `references/`, and empty `dune-development/` directories.

---

## Optional Laravel Boost integration

If your repository also installs [Laravel Boost](https://github.com/laravel/boost) to supply Laravel ecosystem guidelines and optional MCP tooling, preconfigure `boost.json` with default paths (do not customize output paths for Dune resources):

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

Run `vendor/bin/dune sync && vendor/bin/dune doctor` after every `php artisan boost:install` or `php artisan boost:update`. When Boost writes a `<laravel-boost-guidelines>` block containing Dune's marked section, `dune sync` preserves it in place and strips any duplicate native block while leaving consumer instructions intact. Dune never invokes Artisan or edits `boost.json`. During a clean cutover, delete any old hand-copied generic Dune instruction files separately, and if you later uninstall Boost, remove its generated blocks/config and run `vendor/bin/dune sync` to restore native sections.

---

## Agent context and verification

Keep startup guidance focused on decisions agents need early. Put detailed procedures in linked references and include the space needed for complete instructions. Dune publishes the full resource contents. Use `vendor/bin/dune rules` and `coverage` to inspect rules and limitations; `vendor/bin/dune ci` runs the mandatory checks, including PHPStan Level 8. Keep credentials out of agent files and verification evidence.
