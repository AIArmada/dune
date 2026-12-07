<!-- dune:guidelines:start -->

# Dune

After requiring `aiarmada/dune` in root `require-dev`, read the bundled `vendor/aiarmada/dune/resources/boost/skills/dune-development/references/bootstrap-and-conversion.md` before runtime changes (in Dune itself, read the corresponding `resources/boost/` source). Composer require alone does not publish agent context. Classify and normalize the repository; snapshot existing Laravel routes before conversion; run `vendor/bin/dune install --dry-run && vendor/bin/dune install`; load the published `dune-development` skill and all references. Native publishing does not require Boost (sync and doctor after optional Boost).

Inspect: `vendor/bin/dune rules`, `vendor/bin/dune inventory`, `vendor/bin/dune doctor`.
Invariants: dev-only (no `AIArmada\Dune\*` runtime imports); never edit `.dune/*` (use `dune sync`); never suppress checks or retain superseded code.
Complete the canonical protocol: scaffold, wire, migrate, test, format, refactor, format, sync, doctor, `composer ci`, applicable behavioral verification and clean no-dev runtime proof. `composer test` alone is not the adoption gate. Report unverified checks.

<!-- dune:guidelines:end -->
