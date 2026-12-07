<!-- dune:guidelines:start -->

# Dune

Composer require alone does not publish agent context. Read bundled `references/bootstrap-and-conversion.md` in the Dune skill; classify, normalize, then `vendor/bin/dune install --dry-run && vendor/bin/dune install`. Load published `dune-development`; sync after optional Boost.

Inspect `vendor/bin/dune rules`, inventory, doctor. Dev-only; no suppressions or legacy. Follow full adoption gate: `composer ci`, not just `composer test`.

<!-- dune:guidelines:end -->
