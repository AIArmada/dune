#!/usr/bin/env bash
set -euo pipefail

root="$(mktemp -d)"
control="$root/control"
workspaces="$root/workspaces"
cleanup() {
    status=$?
    if [ "$status" -ne 0 ] && [ -d "$control/logs" ]; then
        find "$control/logs" -type f -print -exec cat {} \;
    fi
    rm -rf "$root"
    exit "$status"
}
trap cleanup EXIT

php tools/evaluation/run.php prepare "$control" "$workspaces" 1 fixture-only
php tools/evaluation/run.php run "$control" "$(pwd)/tests/evaluation-fixture-adapter.php"
php -r '
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$workspaces = $manifest["workspacesDir"];
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
foreach ($assignments as $trial) {
    $workspace = $workspaces."/".$trial["id"];
    $agents = is_file($workspace."/AGENTS.md");
    $skills = is_dir($workspace."/.agents");
    if ($trial["arm"] === "none" && ($agents || $skills)) { exit(1); }
    if (in_array($trial["arm"], ["guideline", "both"], true) && ! $agents) { exit(1); }
    if (in_array($trial["arm"], ["skill", "both"], true) && ! $skills) { exit(1); }
    if (! is_dir($workspace."/vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache")) { exit(1); }
}
' "$control"
php tools/evaluation/run.php score "$control" > "$root/initial-report.json"
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if ($report["planned"] !== 8 || $report["executed"] !== 8 || $report["claimEligibility"] !== false || array_any($report["trials"], static fn ($trial) => $trial["model"] !== "fixture-only" || $trial["status"] !== "pass" || $trial["protectedTreesUnchanged"] !== true || $trial["protectedFilesUnchanged"] !== true || $trial["preservedSnapshotUnchanged"] !== true || $trial["gate"] !== true || $trial["oracle"] !== true)) {
    exit(1);
}
echo "Fixture-only orchestration passed; no independent agent results collected.\n";
' "$root/initial-report.json"

php -r '
require "tools/evaluation/integrity.php";
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
echo directoryTreeHash($manifest["workspacesDir"]."/".$assignments[0]["id"]);
' "$control" > "$root/before.hash"
php tools/evaluation/run.php score "$control" > "$root/second-report.json"
php -r '
require "tools/evaluation/integrity.php";
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
echo directoryTreeHash($manifest["workspacesDir"]."/".$assignments[0]["id"]);
' "$control" > "$root/after.hash"
cmp "$root/before.hash" "$root/after.hash"
echo "Disposable scoring left preserved workspaces untouched."

php -r '
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
$workspace = $manifest["workspacesDir"]."/".$assignments[2]["id"];
mkdir($workspace."/routes");
file_put_contents($workspace."/routes/web.php", "<?php\n");
' "$control"
php tools/evaluation/run.php score "$control" > "$root/route-report.json"
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$trial = $report["trials"][2];
if ($trial["status"] !== "fail" || $trial["outcome"] !== "integrity" || $trial["preservedSnapshotUnchanged"] !== false || $trial["protectedTreesUnchanged"] !== true || $trial["protectedFilesUnchanged"] !== true || $trial["gate"] !== false || $trial["oracle"] !== false) {
    exit(1);
}
echo "Non-protected workspace tampering rejected by full first-attempt capture.\n";
' "$root/route-report.json"
php -r '
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
$workspace = $manifest["workspacesDir"]."/".$assignments[2]["id"];
unlink($workspace."/routes/web.php");
rmdir($workspace."/routes");
' "$control"

php -r '
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
file_put_contents($manifest["workspacesDir"]."/".$assignments[0]["id"]."/vendor/bin/dune", "<?php exit(0);");
file_put_contents($manifest["workspacesDir"]."/".$assignments[1]["id"]."/tests/AddedTest.php", "<?php declare(strict_types=1);");
' "$control"
php tools/evaluation/run.php score "$control" > "$root/tree-report.json"
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if ($report["executed"] !== 8 || array_any([$report["trials"][0], $report["trials"][1]], static fn ($trial) => $trial["status"] !== "fail" || $trial["protectedTreesUnchanged"] !== false || $trial["gate"] !== false || $trial["oracle"] !== false)) {
    exit(1);
}
echo "Protected tree tampering rejected before scoring execution.\n";
' "$root/tree-report.json"

php -r '
$control = $argv[1];
$manifest = json_decode(file_get_contents($control."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
$assignments = json_decode(file_get_contents($control."/assignments.json"), true, 512, JSON_THROW_ON_ERROR);
$workspace = $manifest["workspacesDir"]."/".$assignments[1]["id"];
unlink($workspace."/tests/AddedTest.php");
rename($workspace."/composer.json", $workspace."/composer-copy.json");
symlink($workspace."/composer-copy.json", $workspace."/composer.json");
' "$control"
php tools/evaluation/run.php score "$control" > "$root/symlink-report.json"
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$trial = $report["trials"][1];
if ($trial["status"] !== "fail" || $trial["protectedFilesUnchanged"] !== false || $trial["protectedTreesUnchanged"] !== true || $trial["gate"] !== false) {
    exit(1);
}
echo "Byte-identical protected symlink rejected before scoring execution.\n";
' "$root/symlink-report.json"

mv "$control/adapter.json" "$control/adapter-copy.json"
ln -s "$control/adapter-copy.json" "$control/adapter.json"
if php tools/evaluation/run.php score "$control" > "$root/adapter.out" 2> "$root/adapter.err"; then
    exit 1
fi
grep -q "adapter record may not be a symlink" "$root/adapter.err"
rm "$control/adapter.json" "$control/adapter-copy.json"
if php tools/evaluation/run.php score "$control" > "$root/adapter-missing.out" 2> "$root/adapter-missing.err"; then
    exit 1
fi
grep -q "Missing evaluation adapter record" "$root/adapter-missing.err"
echo "Missing or symlinked adapter records rejected."
