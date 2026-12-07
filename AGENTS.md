<!-- dune:guidelines:start -->

# Dune

After requiring `aiarmada/dune`, run `bin/dune install --dry-run && bin/dune install`, then load `dune-development` (sync after optional Boost).

Inspect: `bin/dune rules`, `bin/dune inventory`, `bin/dune doctor`.
Invariants: dev-only (no `AIArmada\Dune\*` runtime imports); never edit `.dune/*` (use `dune sync`); never suppress checks.
Run `composer test` before finishing.

<!-- dune:guidelines:end -->
