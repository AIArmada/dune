<!-- dune:guidelines:start -->

# Dune

Agent-first: minimize architectural ambiguity. One canonical path per responsibility.
Composer require alone does not publish agent context. Read `bootstrap-and-conversion.md`; classify, normalize, `bin/dune install --dry-run && bin/dune install`. Use `dune-development`; sync after Boost.
Run `bin/dune rules`, inventory, doctor. Use `bin/dune diagnose --json` for actionable findings; never treat filtered output or a blocked check as conformance. Dev-only; fail closed; no suppressions or legacy. `composer ci`, not `composer test`.

<!-- dune:guidelines:end -->
