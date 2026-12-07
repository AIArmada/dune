<!-- dune:guidelines:start -->

# Dune

After requiring `aiarmada/dune`, run `vendor/bin/dune install --dry-run && vendor/bin/dune install`, then load `dune-development` (sync after optional Boost).

Inspect: `vendor/bin/dune rules`, `vendor/bin/dune inventory`, `vendor/bin/dune doctor`.
Invariants: dev-only (no `AIArmada\Dune\*` runtime imports); never edit `.dune/*` (use `dune sync`); never suppress checks.
Run `composer test` before finishing.

<!-- dune:guidelines:end -->
