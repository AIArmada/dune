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

# Exercise actual paired orchestration and shared scoring with a reduced fixture-only matrix.
policy="$root/policy"
mkdir -p "$policy"
cp -a src bin resources composer.json "$policy/"
printf '\n' >> "$policy/resources/boost/guidelines/core.blade.php"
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
$trials = array_values(array_filter($trials, static fn ($trial) => $trial["arm"] === "none" && $trial["task"] === "public-api"));
if (count($trials) !== 1) { exit(1); }
file_put_contents($file, json_encode($trials, JSON_THROW_ON_ERROR));
$file = $root."/protocol.json";
$protocol = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$protocol["arms"] = ["none"];
$protocol["tasks"] = ["public-api"];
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
php tools/evaluation/run.php compare "$baseline" "$revised" > "$root/paired-report.json"
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$group = $report["groups"][json_encode(["fixture-only","public-api","none"])];
if ($group["baseline"]["outcomes"]["pass"] !== 1 || $group["revised"]["outcomes"]["pass"] !== 1 || $group["pairedExecuted"] !== 1 || $group["pairedGains"] !== 0 || $group["pairedLosses"] !== 0 || $group["baseline"]["firstAttemptsObserved"] !== 1 || $group["baseline"]["firstAttemptsPassed"] !== 0 || $group["revised"]["firstAttemptsPassed"] !== 0 || $group["revised"]["adapterTelemetry"]["steps"] !== ["reportedTrials" => 1, "total" => 1]) {
    exit(1);
}
echo "Paired fixture orchestration and independent first-attempt failure scoring passed; no real agent evidence.\n";
' "$root/paired-report.json"
