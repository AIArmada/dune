#!/usr/bin/env bash
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$(mktemp -d)"
trap 'rm -rf "$root"' EXIT
php "$here/context-fixture.php" "$root"
for dir in "$root" "$root/apps/first" "$root/apps/second"; do
  composer --working-dir="$dir" install --no-interaction --prefer-dist
done
status=0
php "$here/context-fixture.php" "$root" run >"$root/stdout" 2>"$root/stderr" || status=$?
cat "$root/stdout" "$root/stderr"
test "$status" -eq 1
grep -F 'apps/second/app/Features/Shipping/Actions/Write.php' "$root/stderr"
grep -F 'table:invoices_second' "$root/stderr"
if grep -F 'table:invoices_first' "$root/stderr"; then
  exit 1
fi
rm "$root/apps/second/app/Features/Shipping/Actions/Write.php"
php "$here/context-fixture.php" "$root" run
echo 'PASS real independent Composer/PHPStan contexts reject only the foreign model write'
