#!/usr/bin/env bash
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$(mktemp -d)"
trap 'rm -rf "$root"' EXIT
php "$here/context-fixture.php" "$root"
for dir in "$root" "$root/apps/first" "$root/apps/second"; do
  composer --working-dir="$dir" install --no-interaction --prefer-dist
done
cd "$root"
vendor/bin/dune install
vendor/bin/dune doctor
vendor/bin/dune architecture
vendor/bin/dune inventory > inventory.json
php -r '
$rows = array_column(json_decode(file_get_contents("inventory.json"), true, 512, JSON_THROW_ON_ERROR), null, "member");
$shared = $rows["packages/shared"];
if ($shared["package"] !== "example/shared" || $shared["member_application"] || $shared["domains"] !== ["first", "second"] || !in_array("apps/first", $shared["observed_composer_contexts"], true) || !in_array("apps/second", $shared["observed_composer_contexts"], true)) { exit(1); }
foreach (["apps/first", "apps/second"] as $member) {
    if (!$rows[$member]["member_application"] || $rows[$member]["namespace"] !== "App" || $rows[$member]["installed_local_dependency_evidence"][$member]["dependencies"]["example/shared"]["packages"][0]["member"] !== "packages/shared") { exit(1); }
}
'
status=0
vendor/bin/dune diagnose --json > foreign-write.json 2> cold-cache.log || status=$?
cat cold-cache.log
cat foreign-write.json
test "$status" -eq 1
php -r '
$report = json_decode(file_get_contents("foreign-write.json"), true, 512, JSON_THROW_ON_ERROR);
if ($report["status"] !== "violations" || $report["violations"] !== 1 || $report["unknowns"] !== 0 || $report["blockers"] !== [] || count($report["findings"]) !== 1) { exit(1); }
$f = $report["findings"][0];
if ($f["file"] !== "apps/second/app/Features/Shipping/Actions/Write.php" || $f["rule"] !== "architecture.writeOwner" || $f["classification"] !== "violation" || $f["context"] !== "apps/second" || $f["resources"][0]["resource"] !== "table:invoices_second" || $f["resources"][0]["owner"]["feature_id"] !== "apps/second/app/Features/Billing") { exit(1); }
'
status=0
vendor/bin/dune diagnose --json > foreign-write-warm.json 2> warm-cache.log || status=$?
test "$status" -eq 1
cmp foreign-write.json foreign-write-warm.json
cat warm-cache.log
grep -E 'Result cache restored.*0 files will be reanalysed' warm-cache.log
test "$(find .dune/cache/phpstan -name resultCache.php -type f | wc -l)" -ge 2
test -z "$(find .dune/cache/phpstan -name scratch -type d)"
for member in .dune/cache/phpstan/*; do
  mkdir "$member/scratch"
  printf 'stale scratch data' > "$member/scratch/stale.txt"
done
status=0
vendor/bin/dune diagnose --json > restored-result-only.json 2> restored-result-only.log || status=$?
test "$status" -eq 1
cmp foreign-write.json restored-result-only.json
grep -E 'Result cache restored.*0 files will be reanalysed' restored-result-only.log
test -z "$(find .dune/cache/phpstan -name scratch -type d)"
rm "$root/apps/second/app/Features/Shipping/Actions/Write.php"
vendor/bin/dune diagnose --json > clean.json
php -r '$report = json_decode(file_get_contents("clean.json"), true, 512, JSON_THROW_ON_ERROR); exit($report["status"] === "clean" && $report["findings"] === [] && $report["blockers"] === [] ? 0 : 1);'
cat > apps/second/app/Features/Shipping/Actions/TypeProbe.php <<'PHP'
<?php

namespace App\Features\Shipping\Actions;

final class TypeProbe
{
    /** @param list<int>|null $values */
    public function countValues(?array $values): int
    {
        return count($values);
    }
}
PHP
status=0
vendor/bin/dune diagnose --json > type-violation.json 2> incremental-cache.log || status=$?
cat incremental-cache.log
grep -E 'Result cache restored.*1 file will be reanalysed' incremental-cache.log
test "$status" -eq 1
php -r '
$report = json_decode(file_get_contents("type-violation.json"), true, 512, JSON_THROW_ON_ERROR);
if ($report["status"] !== "violations" || $report["violations"] !== 1 || $report["blockers"] !== [] || count($report["findings"]) !== 1) { exit(1); }
$f = $report["findings"][0];
if ($f["file"] !== "apps/second/app/Features/Shipping/Actions/TypeProbe.php" || $f["rule"] !== "argument.type" || $f["context"] !== "apps/second" || $f["classification"] !== "violation") { exit(1); }
'
status=0
vendor/bin/dune check > type-check.log 2>&1 || status=$?
test "$status" -eq 1
grep -F 'apps/second/app/Features/Shipping/Actions/TypeProbe.php:' type-check.log | grep -F '[argument.type]'
rm apps/second/app/Features/Shipping/Actions/TypeProbe.php
vendor/bin/dune check
export APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
for member in first second; do
  vendor/bin/dune routes:snapshot "apps/$member" > "$member-routes.json"
  grep -F "$member.show" "$member-routes.json"
  vendor/bin/dune cache:check "apps/$member"
  test ! -e "apps/$member/vendor/aiarmada/dune"
  composer --working-dir="apps/$member" install --no-dev --no-interaction --prefer-dist
  php "apps/$member/artisan" route:list --json | grep -F "$member.show"
done
if vendor/bin/dune routes:snapshot > ambiguous.log 2>&1; then
  echo 'Dune accepted ambiguous application selection' >&2
  exit 1
fi
grep -F 'Multiple Laravel applications' ambiguous.log
echo 'PHPStan context timings (seconds):'
for phase in cold warm incremental; do
  printf '%s: ' "$phase"
  awk '/Elapsed time:/{sum += $(NF-1)} END {printf "%.2f\n", sum}' "$phase-cache.log"
done
echo 'PASS real independent Laravel applications and shared package use isolated contexts, native routes and caches'
