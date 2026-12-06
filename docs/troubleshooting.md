# Troubleshooting

| Symptom | Correction |
| --- | --- |
| Dependency conflict | Check PHP and compatible Composer constraints, composer why-not |
| Test namespace in production | Move to autoload-dev, correct generator |
| Ambiguous/symlinked roots | Align manifests and actual PSR-4 paths |
| Abstract/missing writer | Transfer real writes to concrete local action/persistence |
| Duplicate resource | One owner, explicit owner API |
| Unresolved model table | Literal or finite declared targets |
| Managed configuration drift | Preview and run dune sync |
| Scaffold collision | Review existing files; sync only canonical Platform |
| Test skipped/missing | Correct environment, services and selection |
| Receipt failure | Verify all exits, artifacts, revision, shard set |
| Cache parity failure | Check stale caches, registration and route groups |
| Production Dune dependency | Remove runtime imports and stale caches |
| Boost resources absent | Verify package selection, skill and agent paths |

Reduce potential framework false positives to a minimal positive/negative fixture, exact revision and rule ID. No blanket waivers.
