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
status=0
vendor/bin/dune analyse >"$root/stdout" 2>"$root/stderr" || status=$?
cat "$root/stdout" "$root/stderr"
test "$status" -eq 1
grep -F 'apps/second/app/Features/Shipping/Actions/Write.php' "$root/stderr"
grep -F 'table:invoices_second' "$root/stderr"
if grep -F 'table:invoices_first' "$root/stderr"; then
  exit 1
fi
rm "$root/apps/second/app/Features/Shipping/Actions/Write.php"
vendor/bin/dune analyse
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
echo 'PASS real independent Laravel applications and shared package use isolated contexts, native routes and caches'
