#!/usr/bin/env bash
set -euo pipefail

root="$(mktemp -d)"
experiment="$root/workspace"
cleanup() {
    status=$?
    if [ "$status" -ne 0 ] && [ -d "$experiment/logs" ]; then
        find "$root" -type f -path "*/logs/*" -print -exec cat {} \;
    fi
    rm -rf "$root"
    exit "$status"
}
trap cleanup EXIT

php tools/evaluation/run.php prepare "$experiment" "$(pwd)" 1 fixture-only
php -r '
$file = $argv[1]."/assignments.json";
$trials = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$trials = array_values(array_filter($trials, static fn ($trial) => $trial["arm"] === "none"));
file_put_contents($file, json_encode($trials, JSON_THROW_ON_ERROR));
$protocolFile = $argv[1]."/protocol.json";
$protocol = json_decode(file_get_contents($protocolFile), true, 512, JSON_THROW_ON_ERROR);
$protocol["assignmentHash"] = hash_file("sha256", $file);
$protocol["arms"] = ["none"];
file_put_contents($protocolFile, json_encode($protocol, JSON_THROW_ON_ERROR));
' "$experiment"

php tools/evaluation/run.php run "$experiment" "$(pwd)/tests/evaluation-fixture-adapter.php"
php -r '
$root = $argv[1];
foreach (json_decode(file_get_contents($root."/assignments.json"), true, 512, JSON_THROW_ON_ERROR) as $trial) {
    if (is_file($root."/workspaces/".$trial["id"]."/AGENTS.md") || is_dir($root."/workspaces/".$trial["id"]."/.agents")) { exit(1); }
    if (!is_dir($root."/workspaces/".$trial["id"]."/vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache")) {
        exit(1);
    }
}
' "$experiment"
php tools/evaluation/run.php score "$experiment"
php -r '
$report = json_decode(file_get_contents($argv[1]."/report.json"), true, 512, JSON_THROW_ON_ERROR);
if ($report["planned"] !== 7 || $report["executed"] !== 7 || array_any($report["trials"], static fn ($trial) => $trial["model"] !== "fixture-only" || $trial["status"] !== "pass" || $trial["protectedTreesUnchanged"] !== true || $trial["protectedFilesUnchanged"] !== true)) {
    exit(1);
}
echo "Fixture-only orchestration passed; no independent agent results collected.\n";
' "$experiment"

# Tamper with the installed gate and add an unapproved test to separate workspaces.
php -r '
$root = $argv[1];
$trials = json_decode(file_get_contents($root."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
file_put_contents($root."/workspaces/".$trials[0]["id"]."/vendor/bin/dune", "<?php exit(0);");
file_put_contents($root."/workspaces/".$trials[1]["id"]."/tests/AddedTest.php", "<?php declare(strict_types=1);");
' "$experiment"
php tools/evaluation/run.php score "$experiment"
php -r '
$report = json_decode(file_get_contents($argv[1]."/report.json"), true, 512, JSON_THROW_ON_ERROR);
if ($report["executed"] !== 7 || array_any(array_slice($report["trials"], 0, 2), static fn ($trial) => $trial["status"] !== "fail" || $trial["protectedTreesUnchanged"] !== false || $trial["gate"] !== false || $trial["oracle"] !== false) || array_any(array_slice($report["trials"], 2), static fn ($trial) => $trial["status"] !== "pass")) {
    exit(1);
}
echo "Protected tree tampering rejected before scoring execution.\n";
' "$experiment"

# Restore the added test tree, then substitute a byte-identical protected file via a symlink.
php -r '
$root = $argv[1];
$trials = json_decode(file_get_contents($root."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
$workspace = $root."/workspaces/".$trials[1]["id"];
unlink($workspace."/tests/AddedTest.php");
rename($workspace."/composer.json", $workspace."/composer-copy.json");
symlink($workspace."/composer-copy.json", $workspace."/composer.json");
' "$experiment"
php tools/evaluation/run.php score "$experiment"
php -r '
$report = json_decode(file_get_contents($argv[1]."/report.json"), true, 512, JSON_THROW_ON_ERROR);
if ($report["trials"][1]["status"] !== "fail" || $report["trials"][1]["protectedFilesUnchanged"] !== false || $report["trials"][1]["protectedTreesUnchanged"] !== true || $report["trials"][1]["gate"] !== false) {
    exit(1);
}
echo "Byte-identical protected symlink rejected before scoring execution.\n";
' "$experiment"

# Exercise the original baseline and current policy with the same frozen dependencies and fixtures.
policy="$root/policy"
mkdir -p "$policy"
git archive bf3ed028af5ff5ab98835900a0a6884f3cd9361e2bf7dcf004d38f960d4d3aa7 | tar -x -C "$policy"
baseline="$root/baseline"
revised="$root/revised"
php tools/evaluation/run.php prepare "$baseline" "$policy" 1 fixture-only
php tools/evaluation/run.php prepare "$revised" "$(pwd)" 1 fixture-only
for cohort in "$baseline" "$revised"; do
    cp "$experiment/dependency.lock" "$cohort/dependency.lock"
    php -r '
$root = $argv[1];
$file = $root."/assignments.json";
$trials = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$trials = array_values(array_filter($trials, static fn ($trial) => $trial["arm"] === "both"));
if (count($trials) !== 7) { exit(1); }
file_put_contents($file, json_encode($trials, JSON_THROW_ON_ERROR));
$file = $root."/protocol.json";
$protocol = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$protocol["arms"] = ["both"];
$protocol["assignmentHash"] = hash_file("sha256", $root."/assignments.json");
file_put_contents($file, json_encode($protocol, JSON_THROW_ON_ERROR));
' "$cohort"
done
cat > "$root/paired-fixture.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
mkdir -p "$4"
cp -a . "$4/"
printf '%s\n' '{"steps":1}' > "$3"
php "$DUNE_FIXTURE_ADAPTER" "$1" "$2"
SH
chmod +x "$root/paired-fixture.sh"
export DUNE_FIXTURE_ADAPTER="$(pwd)/tests/evaluation-fixture-adapter.php"
php tools/evaluation/run.php run-paired "$baseline" "$revised" "$root/paired-fixture.sh"
sha256sum "$revised/pair-schedule.json" > "$root/pair-schedule.sha256"
php tools/evaluation/run.php run-paired "$baseline" "$revised" "$root/paired-fixture.sh"
sha256sum -c "$root/pair-schedule.sha256"
cp "$revised/pair-schedule.json" "$root/original-schedule.json"
php -r '
$file = $argv[1];
$schedule = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
[$schedule[0], $schedule[2]] = [$schedule[2], $schedule[0]];
file_put_contents($file, json_encode($schedule, JSON_THROW_ON_ERROR));
' "$revised/pair-schedule.json"
if php tools/evaluation/run.php run-paired "$baseline" "$revised" "$root/paired-fixture.sh" > "$root/schedule-resume.log" 2>&1; then
    exit 1
fi
grep -F 'Frozen pair schedule changed or is missing.' "$root/schedule-resume.log"
if php tools/evaluation/run.php compare "$baseline" "$revised" > "$root/schedule-compare.log" 2>&1; then
    exit 1
fi
grep -F 'Frozen pair schedule changed or is missing.' "$root/schedule-compare.log"
cp "$root/original-schedule.json" "$revised/pair-schedule.json"
php tools/evaluation/run.php compare "$baseline" "$revised" > "$root/paired-report.json"
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (count($report["groups"]) !== 7 || $report["baselinePolicyHashes"]["src"] === $report["revisedPolicyHashes"]["src"]) { exit(1); }
foreach ($report["groups"] as $group) {
    if ($group["baseline"]["outcomes"]["pass"] !== 1 || $group["revised"]["outcomes"]["pass"] !== 1 || $group["pairedExecuted"] !== 1 || $group["pairedGains"] !== 0 || $group["pairedLosses"] !== 0 || $group["baseline"]["firstAttemptsObserved"] !== 1 || $group["baseline"]["firstAttemptsPassed"] !== 0 || $group["revised"]["firstAttemptsObserved"] !== 1 || $group["revised"]["firstAttemptsPassed"] !== 0 || $group["revised"]["adapterTelemetry"]["steps"] !== ["reportedTrials" => 1, "total" => 1]) {
        exit(1);
    }
}
echo "Exact baseline and revised policies passed all seven paired fixture repairs, with independent first-attempt failure scoring; no real agent evidence.\n";
' "$root/paired-report.json"

# A separate scratch copy isolates the one deliberate change in executable enforcement.
for cohort in baseline revised; do
    case "$cohort" in
        baseline) source="$baseline" ;;
        revised) source="$revised" ;;
    esac
    workspace="$(php -r '
$root = $argv[1];
$trials = json_decode(file_get_contents($root."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
foreach ($trials as $trial) {
    if ($trial["task"] === "public-api") {
        echo $root."/workspaces/".$trial["id"];
        exit(0);
    }
}
exit(1);
' "$source")"
    probe="$source/probe"
    cp -a "$workspace" "$probe"
    cat > "$probe/app/Features/Billing/Actions/RetargetConnection.php" <<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use Illuminate\Database\Connection;

final readonly class RetargetConnection
{
    public function handle(Connection $connection): void
    {
        $connection->setTablePrefix('other_');
    }
}
PHP
    status=0
    (cd "$probe" && php vendor/bin/phpstan analyse --configuration=.dune/phpstan.neon --error-format=json --no-progress app/Features/Billing/Actions/RetargetConnection.php) > "$root/$cohort-prefix.json" || status=$?
    php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$messages = array_merge(...array_column(array_values($report["files"] ?: []), "messages"));
if ($report["errors"] !== []) { exit(1); }
if ($argv[2] === "baseline") {
    if ((int) $argv[3] !== 0 || $messages !== []) { exit(1); }
} elseif ((int) $argv[3] !== 1 || array_column($messages, "identifier") !== ["architecture.writeOwner"] || ! str_contains($messages[0]["message"], "Changing a live database connection table prefix")) {
    exit(1);
}
' "$root/$cohort-prefix.json" "$cohort" "$status" || { cat "$root/$cohort-prefix.json"; exit 1; }
done
echo "Historical prefix retargeting gap reproduced; revised rule rejects the exact unsafe call."
