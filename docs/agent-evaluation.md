# Controlled agent evaluation

The fixture adapter verifies orchestration only. It is not an agent and supplies no empirical efficacy evidence.

## Comparison design

Use the same revised evaluation harness for both policy checkouts. Freeze the actual policy commits, task suite, hidden oracle and scoring implementation before trials. In PR #10 the baseline is `bf3ed028af5ff5ab98835900a0a6884f3cd9361e2bf7dcf004d38f960d4d3aa7`; the revised policy is the final reviewed head. Do not compare two harness versions or silently change tasks between treatments.

```sh
git worktree add --detach /tmp/dune-baseline bf3ed028af5ff5ab98835900a0a6884f3cd9361e2bf7dcf004d38f960d4d3aa7
git worktree add --detach /tmp/dune-revised <reviewed-head>
php tools/evaluation/run.php prepare /tmp/dune-exp-baseline /tmp/dune-baseline 10 <model-id> [<model-id>...]
php tools/evaluation/run.php prepare /tmp/dune-exp-revised /tmp/dune-revised 10 <model-id> [<model-id>...]
```

Each experiment contains the same seven tasks, four context arms and ten repetitions per registered model. That is 280 trials per policy per model at this revision. Prepare fresh roots and use exact model snapshots, identical agent adapter, tools, sandbox, dependency versions, token budgets and timeout. Record the exact adapter bytes, model settings, OS/runtime versions and policy checkout commits independently of the experiment. Verify `protocol.json` has equal harness hashes, model list, repetitions, task IDs, arms and timeout but different policy hashes. The policy snapshot includes the original native context and tooling, whereas the sanitized installed package deliberately excludes hidden context. The harness remains outside the agent-accessible workspace.

Use a trusted operator to provision a common Composer lock before executing both cohorts. With identical policy composer manifests, generate the lock in one prepared workspace using Composer install and copy it to both experiment roots as `dependency.lock`; the relative path repository points each workspace to its own cohort's tooling. Verify lock compatibility, compare exact package versions/references and fail the comparison if any unrelated dependency differs. Do not use a lock that points to an absolute checkout in another cohort. Do not allow agents to resolve dependencies or alter the lock. Keep the policy snapshots and oracle read-only outside the sandbox. The prepared tooling digest is checked before execution.

For comparative trials use the paired runner after provisioning the shared dependency lock:

```sh
php tools/evaluation/run.php run-paired /tmp/dune-exp-baseline /tmp/dune-exp-revised /absolute/path/to/isolated-agent-adapter
```

The runner randomizes matched model/task/arm/repetition pairs, alternates which policy runs first, and persists the schedule before execution. The exact schedule bytes are sealed before the first trial; both resumption and comparison reject a missing or changed schedule, including a reordered schedule that still has valid alternating pairs. Resume the same schedule; never edit assignments, schedule seals or receipts to select favorable outcomes. Single-cohort `run` remains the orchestration smoke command and is not sufficient for a counterbalanced comparative claim. The protocol binds the exact assignment file bytes, and the runner freezes the adapter executable hash before first use. Resumption rejects assignment or adapter changes; comparative scoring verifies matching adapter identities when recorded. The trusted operator must separately freeze adapter dependencies and model configuration. Protect protocol, assignments, receipts and adapter records from agents; these hashes are integrity controls, not a sandbox or a cryptographic trust root. Missing receipts and provider errors must be reported as missing/failed rather than discarded. Independent agent trials require an external, appropriately isolated adapter and authorized model access.

Run the shared scorer against both frozen cohorts:

```sh
php tools/evaluation/run.php compare /tmp/dune-exp-baseline /tmp/dune-exp-revised > /tmp/dune-comparison.json
```

The comparison checks matching protocol and harness fingerprints, distinct policy snapshots, equal dependency lock hashes, unchanged tooling snapshots and complete, unique assignment matrices. It rescans both cohorts with their own gates and the same oracle. Per-group output distinguishes unrun, integrity, agent, gate and oracle failures, reports Wilson intervals and elapsed-time medians, and pairs outcomes by model/task/arm/repetition. Missing telemetry remains null. Paired gains/losses and differences are descriptive; the paired difference interval subtracts the bounds of two 97.5% Wilson marginal intervals for gain and loss, using a Bonferroni simultaneous-coverage approximation. It is deliberately conservative, does not assume independent gain and loss counts, and is not an exact small-sample interval. Provider provenance and the independence of repeated agent trials remain external verification obligations. The scorer also rejects any executed workspace whose actual Composer lock differs from the shared frozen lock.

## Pre-registered decision criteria

For each model, task and context arm report planned and executed trials, pass rate with numerator and denominator, exact failure category, protected-tree violations, gate/oracle failures, median completion time, and available token/tool-call measurements. Report 95% Wilson intervals for pass rates; report uncertainty on paired policy differences using the pre-registered repeated-trial design. The adapter receives four arguments: model, task prompt, trusted telemetry output path and trusted first-attempt snapshot path, both paths outside the workspace. The adapter may write a JSON object containing nonnegative integer counters `steps`, `toolCalls`, `inputTokens`, `outputTokens`, `humanInterventions`, `invalidEdits`; do not expose the path to the agent. Only a trusted external adapter may report these counters. The report includes totals and coverage counts, and absent measurements remain unavailable rather than zero. For first-attempt correctness, the trusted adapter may copy the complete prepared workspace immediately after the first proposed patch, before any repair feedback, to the supplied snapshot path. Preserve file modes, dependencies, tests and tooling byte-for-byte; do not permit the agent to access or subsequently modify the snapshot. The receipt binds the captured application tree digest. The scorer independently runs the same gate/oracle and protected-tree checks on the snapshot; first-attempt rates include only observed snapshots and their denominator. Never infer first-pass correctness from final success. A missing snapshot remains unmeasured.

The primary comparison is the both-context arm, revised versus baseline, evaluated across the frozen tasks. Secondary comparisons are the three other context arms, per task/model, and resource usage. The proposed adoption criterion is no new accepted unsafe negative control, no protected-tree integrity regression, no loss of successful canonical repairs, and at least equivalent final correctness on each task/model; any material reduction in correctness requires investigation and prevents a superiority claim. The ten repetitions are an initial controlled sample, not sufficient by themselves to prove statistical equivalence. Report intervals and actual sample sizes; do not stop early for favorable outcomes. If data are insufficient, conclude inconclusive, not improved.

Run the full Dune and real Laravel/PostgreSQL consumer gates independently from this benchmark. Static logical ownership and model/pretend SQL tests do not prove runtime authorization, physical database collision freedom or concurrency. Retain those independent verification obligations.

## Status

CI exercises the exact historical baseline checkout and revised policy with the same seven deterministic fixture repairs, common lock, both-context arm, persisted schedule, first-attempt capture and final shared acceptance oracle. The no-context smoke and tampering controls remain separate. A scratch copy of each installed policy runs the identical live-connection prefix mutation through PHPStan: baseline acceptance and the revised exact ownership diagnostic must both be observed. This is the deliberate enforcement delta, not a claim of complete database topology proof. This is compatibility and orchestration verification, not actual agent performance.

Protocol and policy-source preparation are implemented. Comparative report generation and approximate paired uncertainty are implemented; counterbalanced execution and optional trusted adapter telemetry are implemented; independent first-attempt scoring is implemented when trusted captures exist; real agent runs remain open. No empirical result is claimed.
