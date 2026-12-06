# Hard-cutover adoption

1. Pin baseline and inventory tests, routes, behavior, ownership and CI.
2. Require Dune directly in root require-dev; move test mappings and configure explicit host/external CI.
3. Preview installer; resolve invalid manifests and duplicate resource ownership before wider scans.
4. Group diagnostics by root cause. Move entrypoints, introduce needed immutable APIs, consolidate writes, prove table targets and remove prohibited patterns.
5. Preview and synchronize canonical Platform per modular root; preserve actual feature modules.
6. Replace all embedded generic tooling/Boost copies atomically; preserve consumer-specific policies. No backward compatibility, legacy, leftovers or backfill.
7. Run all static checks, strict tests, distributed CI, fresh migrations, route/cache parity and production boot.
8. Fix genuine generic framework defects upstream with minimal reproductions; no product-specific exceptions.

## Verification journeys

Define verify/harness.json with schema 1 and a journeys object. Each journey has literal argv arrays named launch, doctor, drive, evidence and cleanup, plus nonempty artifacts under verify/evidence/<journey>/.

```json
{"schema":1,"journeys":{"checkout":{"launch":["php","verify/launch.php"],"doctor":["php","verify/doctor.php"],"drive":["php","verify/drive.php"],"evidence":["php","verify/evidence.php"],"cleanup":["php","verify/cleanup.php"],"artifacts":["verify/evidence/checkout/result.json"]}}}
```

These scripts are consumer-provided, not built-in. Use disposable services, capture action/response/independent persistence evidence and clean up only what was launched. Preview verify:run checkout --dry-run, then execute. Stale, missing, empty or symlinked evidence fails; cleanup must preserve evidence. See [VerificationMap](../src/VerificationMap.php) for exact required headings. Dune verifies orchestration, not truth of business assertions.
