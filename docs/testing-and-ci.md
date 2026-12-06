# Testing and CI

Doctor detects managed drift; check runs architecture, formatting, refactoring dry-run and PHPStan; tests executes the strict suite; ci combines gates and applicable cache parity. Keep project-specific verification.

Generated Laravel/Testbench CI uses PostgreSQL 19, verifies its server version and provisions a dedicated safe database. Use pgsql, empty DB_URL and compatible service credentials. Additional services belong to consumers. Optional Composer dune:prepare runs before mandatory gates and receives DUNE_POSTGRES_CONTAINER in generated PostgreSQL CI.

No default-suite/group restriction, recognizable focus, skip, incomplete or empty suite. TIA is disabled. Every conventional *Test.php must be selected and loaded/discovered test identities and dataset counts reconcile with JUnit. Serial default; isolate worker state before DUNE_TEST_PROCESSES=auto or 1–32 workers.

## External CI

Set extra.dune.ci=external, remove generated .github/workflows/dune.yml, preserve custom workflow and checks.

```sh
vendor/bin/dune tests:discover discovery
vendor/bin/dune tests:shard discovery 1/2 shard-1
vendor/bin/dune tests:shard discovery 2/2 shard-2
vendor/bin/dune tests:reconcile discovery shard-1 shard-2
```

Publish discovery XML and metadata, run each shard with both at the same revision/equivalent checkout paths, publish JUnit and receipts to new directories, require every exit to pass and reconcile all receipts. No empty shards. Digests detect corruption, not forgery. Specialized tests need actual services, not hidden skips.

Prove authorization, isolation, rollback, stale/concurrent writes, retries and idempotency with real tests. Route snapshots and cache parity supplement behavior; they do not prove it.
