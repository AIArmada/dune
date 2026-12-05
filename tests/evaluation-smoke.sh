#!/usr/bin/env bash
set -euo pipefail

root="$(mktemp -d)"
experiment="$root/workspace"
cleanup() {
    status=$?
    if [ "$status" -ne 0 ] && [ -d "$experiment/logs" ]; then
        find "$experiment/logs" -type f -print -exec cat {} \;
    fi
    rm -rf "$root"
    exit "$status"
}
trap cleanup EXIT

php tools/evaluation/run.php prepare "$experiment" 1 fixture-only
php -r '
$file = $argv[1]."/assignments.json";
$trials = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$trials = array_values(array_filter($trials, static fn ($trial) => $trial["arm"] === "none"));
file_put_contents($file, json_encode($trials, JSON_THROW_ON_ERROR));
' "$experiment"

php tools/evaluation/run.php run "$experiment" "$(pwd)/tests/evaluation-fixture-adapter.php"
php tools/evaluation/run.php score "$experiment"
php -r '
$report = json_decode(file_get_contents($argv[1]."/report.json"), true, 512, JSON_THROW_ON_ERROR);
if ($report["planned"] !== 2 || $report["executed"] !== 2 || array_any($report["trials"], static fn ($trial) => $trial["model"] !== "fixture-only" || $trial["status"] !== "pass")) {
    exit(1);
}
echo "Fixture-only orchestration passed; no independent agent results collected.\n";
' "$experiment"
