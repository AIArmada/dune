#!/usr/bin/env bash
set -euo pipefail

package="$(cd "$(dirname "$0")/.." && pwd)"
consumer="$(mktemp -d)"
trap 'rm -rf "$consumer"' EXIT
cd "$consumer"

mkdir -p app bootstrap/cache routes storage/framework/{cache,sessions,views} storage/logs config

cat > composer.json <<'JSON'
{
    "name": "dune/consumer",
    "require": {"php": "^8.6", "laravel/framework": "^13.46.0"},
    "require-dev": {"aiarmada/dune": "dev-main", "laravel/boost": "*"},
    "autoload": {"psr-4": {"App\\": "app/"}},
    "scripts": {
        "post-autoload-dump": ["@php artisan package:discover --ansi"]
    }
}
JSON
composer config repositories.dune "{\"type\":\"path\",\"url\":\"$package\",\"options\":{\"symlink\":false,\"versions\":{\"aiarmada/dune\":\"dev-main\"}}}"

cat > artisan <<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
PHP
cat > bootstrap/app.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Foundation\Application;
return Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php', health: '/up')->withMiddleware()->withExceptions()->create();
PHP
cat > bootstrap/providers.php <<'PHP'
<?php
declare(strict_types=1);
return [];
PHP
printf '<?php\n\ndeclare(strict_types=1);\n' > routes/web.php
printf '%s\n' '<?php namespace App; final class Probe {}' > app/Probe.php
export APP_ENV=local APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
composer install --no-interaction --prefer-dist
vendor/bin/dune install
printf '%s\n' '{"agents":["codex","claude_code","cursor","copilot"],"guidelines":true,"skills":["dune-development"],"packages":["aiarmada/dune"],"cloud":false}' > boost.json
rm -rf .agents/skills/dune-development
APP_ENV=local APP_DEBUG=true php artisan boost:install --guidelines --skills --no-interaction
php -r '$content = file_get_contents("AGENTS.md"); if (!preg_match("~<laravel-boost-guidelines>.*?<!-- dune:guidelines:start -->.*?vendor/bin/dune rules.*?<!-- dune:guidelines:end -->.*?</laravel-boost-guidelines>~s", $content)) { exit(1); }'
test ! -e CLAUDE.md
test "$(grep -cF '<!-- dune:guidelines:start -->' AGENTS.md)" = 1
vendor/bin/dune check
vendor/bin/dune doctor
test -f .agents/skills/dune-development/SKILL.md
grep -F '## 1. Post-require bootstrap' .agents/skills/dune-development/SKILL.md
vendor/bin/dune sync
vendor/bin/dune doctor
test "$(grep -cF '<!-- dune:guidelines:start -->' AGENTS.md)" = 1
test "$(grep -cF 'vendor/bin/dune rules' AGENTS.md)" = 1
cmp .agents/skills/dune-development/SKILL.md vendor/aiarmada/dune/resources/boost/skills/dune-development/SKILL.md
cmp .agents/skills/dune-development/references/bootstrap-and-conversion.md vendor/aiarmada/dune/resources/boost/skills/dune-development/references/bootstrap-and-conversion.md
cmp .agents/skills/dune-development/references/laravel-native-first.md vendor/aiarmada/dune/resources/boost/skills/dune-development/references/laravel-native-first.md
cmp .agents/skills/dune-development/references/rules-and-remediation.md vendor/aiarmada/dune/resources/boost/skills/dune-development/references/rules-and-remediation.md
cmp .agents/skills/dune-development/references/verification-and-ci.md vendor/aiarmada/dune/resources/boost/skills/dune-development/references/verification-and-ci.md
APP_ENV=local APP_DEBUG=true php artisan boost:update --no-interaction
vendor/bin/dune check
vendor/bin/dune doctor
vendor/bin/dune sync
vendor/bin/dune doctor
sha256sum AGENTS.md .agents/skills/dune-development/SKILL.md .agents/skills/dune-development/references/*.md > boost-context-before.txt
vendor/bin/dune sync
vendor/bin/dune doctor
sha256sum -c boost-context-before.txt
test "$(grep -cF '<!-- dune:guidelines:start -->' AGENTS.md)" = 1
test "$(grep -cF 'vendor/bin/dune rules' AGENTS.md)" = 1

printf '%s\n' 'Consumer Claude policy' > CLAUDE.md
APP_ENV=local APP_DEBUG=true php artisan boost:update --no-interaction
vendor/bin/dune check
vendor/bin/dune doctor
test "$(grep -cF '<!-- dune:guidelines:start -->' AGENTS.md)" = 1
test "$(grep -cF '<!-- dune:guidelines:start -->' CLAUDE.md)" = 1

cp boost.json boost-config-before.json
sha256sum AGENTS.md CLAUDE.md > boost-guidelines-before.txt
php -r '$c = json_decode(file_get_contents("boost.json"), true, 512, JSON_THROW_ON_ERROR); $c["packages"] = []; file_put_contents("boost.json", json_encode($c, JSON_THROW_ON_ERROR));'
if vendor/bin/dune doctor; then exit 1; fi
vendor/bin/dune sync
sha256sum -c boost-guidelines-before.txt
cp boost-config-before.json boost.json
php -r '$c = json_decode(file_get_contents("boost.json"), true, 512, JSON_THROW_ON_ERROR); $c["guidelines"] = false; file_put_contents("boost.json", json_encode($c, JSON_THROW_ON_ERROR));'
if vendor/bin/dune doctor; then exit 1; fi
vendor/bin/dune sync
sha256sum -c boost-guidelines-before.txt
mv boost-config-before.json boost.json
vendor/bin/dune doctor

rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
APP_ENV=production composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --classmap-authoritative
test ! -e vendor/aiarmada/dune
test ! -e vendor/laravel/boost
php artisan route:list --json
