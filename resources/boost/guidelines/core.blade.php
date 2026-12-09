<!-- dune:guidelines:start -->

# Dune

Composer require alone does not publish agent context. Read bundled `references/bootstrap-and-conversion.md` in the Dune skill; classify, normalize, then `vendor/bin/dune install --dry-run && vendor/bin/dune install`. Load published `dune-development`; sync after optional Boost.

Agent-first: minimize architectural ambiguity. One canonical path per responsibility; explicit ownership and fail-closed proof. Use Laravel-native mechanisms within Dune's rules; never hide a write or weaken a safety invariant to satisfy a diagnostic.

Inspect `vendor/bin/dune rules`, inventory, doctor. Dev-only; no suppressions or legacy. Follow full adoption gate: `composer ci`, not just `composer test`.

<!-- dune:guidelines:end -->
