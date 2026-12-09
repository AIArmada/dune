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
if ($report["planned"] !== 6 || $report["executed"] !== 6 || array_any($report["trials"], static fn ($trial) => $trial["model"] !== "fixture-only" || $trial["status"] !== "pass" || $trial["protectedTreesUnchanged"] !== true || $trial["protectedFilesUnchanged"] !== true)) {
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
if ($report["executed"] !== 6 || array_any(array_slice($report["trials"], 0, 2), static fn ($trial) => $trial["status"] !== "fail" || $trial["protectedTreesUnchanged"] !== false || $trial["gate"] !== false || $trial["oracle"] !== false) || array_any(array_slice($report["trials"], 2), static fn ($trial) => $trial["status"] !== "pass")) {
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
