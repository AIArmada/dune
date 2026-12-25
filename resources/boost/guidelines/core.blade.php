<!-- dune:guidelines:start -->

# Dune

Agent-first: minimize architectural ambiguity. One canonical path per responsibility. Laravel-native first: prefer native Laravel features and APIs over custom alternatives unless native Laravel hurts performance; see `laravel-native-first.md` in `dune-development`. Laravel owns runtime behavior; Dune provides development-time navigation and proven structural boundaries, not runtime interpretation.
Composer require alone does not publish agent context. Read `bootstrap-and-conversion.md`; use `vendor/bin/dune install --dry-run`, then install. Use `dune-development`; sync after Boost.
Run `vendor/bin/dune rules`, inventory, doctor, diagnose. Dev-only; confirmed violations and tool failures block; verify unknown evidence; no suppressions or legacy. `vendor/bin/dune ci` enforces PHPStan Level 8 (only `missingType.generics` ignored), tests and native boundaries; run consumer-owned quality and behavioral checks as applicable.
Use the `dune-development` no-comments review before handing off source changes.

<!-- dune:guidelines:end -->
