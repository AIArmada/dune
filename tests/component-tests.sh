#!/usr/bin/env bash
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
root="$(mktemp -d)"
trap 'rm -rf "$root"' EXIT
git -C "$here" ls-files -z | tar -C "$here" --null -T - -cf - | tar -x -C "$root"
cd "$root"
php -r '
$manifest = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
$manifest["require"]["php"] = "^8.4";
unset($manifest["require-dev"]["laravel/framework"], $manifest["require-dev"]["larastan/larastan"]);
foreach (["database", "cache", "filesystem", "redis", "process", "events", "console"] as $component) {
    $manifest["require-dev"]["illuminate/".$component] = "^13.46.0";
}
file_put_contents("composer.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
'
composer install --no-interaction --prefer-dist
status=0
vendor/bin/pint --test -v || status=1
vendor/bin/rector process --dry-run || status=1
vendor/bin/phpstan analyse --configuration=phpstan.neon --no-progress || status=1
vendor/bin/pest --no-tia --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-risky || status=1
exit "$status"
