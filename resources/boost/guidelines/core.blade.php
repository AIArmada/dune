<!-- dune:guidelines:start -->

# Dune

Run `vendor/bin/dune rules` to discover executable architecture rules and `composer test` before completing changes. Fix violations rather than weakening enforcement. Activate `dune-development` for architectural changes. Dune is development-only; do not introduce runtime dependencies on it.

<!-- dune:guidelines:end -->
