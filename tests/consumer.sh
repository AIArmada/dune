#!/usr/bin/env bash
set -euo pipefail

package="$(cd "$(dirname "$0")/.." && pwd)"
consumer="$(mktemp -d)"
trap 'rm -rf "$consumer"' EXIT
cd "$consumer"

mkdir -p app/Features/Greeting/{Api,Actions,EntryPoints/Http,Routes} database/migrations app/Platform bootstrap/cache routes tests storage/framework/{cache,sessions,views} storage/logs config verify/feature-map resources/views

cat > composer.json <<'JSON'
{
    "name": "dune/consumer",
    "require": {"php": "^8.5", "laravel/framework": "^13.0"},
    "require-dev": {"aiarmada/dune": "dev-main", "laravel/boost": "*"},
    "autoload": {"psr-4": {"App\\": "app/"}},
    "autoload-dev": {"psr-4": {"Tests\\": "tests/"}},
    "config": {"allow-plugins": {"pestphp/pest-plugin": true}},
    "scripts": {
        "post-autoload-dump": ["@php artisan package:discover --ansi"],
        "test": "pest"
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
return Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php')->withMiddleware()->withExceptions()->create();
PHP
cat > bootstrap/providers.php <<'PHP'
<?php
declare(strict_types=1);
return [App\Platform\PlatformServiceProvider::class];
PHP
printf '<?php\n\ndeclare(strict_types=1);\n' > routes/web.php
cat > app/Platform/FeatureCatalog.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Platform;
use RuntimeException;
final class FeatureCatalog
{
    /** @var array<string, list<class-string<FeatureModule>>> */
    private static array $memo = [];

    public static function cachePath(string $root): string
    {
        return $root.'/bootstrap/cache/platform.php';
    }

    /** @return list<class-string<FeatureModule>> */
    public static function load(string $root): array
    {
        if (isset(self::$memo[$root])) {
            return self::$memo[$root];
        }
        $file = self::cachePath($root);
        if (! is_file($file)) {
            return self::$memo[$root] = self::scan($root);
        }
        $data = require $file;
        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException('Invalid platform cache.');
        }
        $providers = [];
        foreach ($data as $provider) {
            if (! is_string($provider) || ! is_subclass_of($provider, FeatureModule::class)) {
                throw new RuntimeException('Invalid cached feature provider.');
            }
            $providers[] = $provider;
        }
        return self::$memo[$root] = $providers;
    }

    /** @return list<class-string<FeatureModule>> */
    public static function scan(string $root): array
    {
        $providers = [];
        foreach (glob($root.'/app/Features/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $manifest = $directory.'/feature.json';
            if (! is_file($manifest)) {
                throw new RuntimeException('Missing feature manifest.');
            }
            $data = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
            $name = basename($directory);
            if (! is_array($data) || ($data['name'] ?? null) !== $name) {
                throw new RuntimeException('Invalid feature manifest.');
            }
            $provider = 'App\\Features\\'.$name.'\\FeatureServiceProvider';
            if (! is_subclass_of($provider, FeatureModule::class)) {
                throw new RuntimeException('Invalid feature provider.');
            }
            $providers[] = $provider;
        }
        return $providers;
    }
}
PHP
cat > app/Platform/PlatformServiceProvider.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Platform;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach (FeatureCatalog::load($this->app->basePath()) as $provider) {
            $this->app->register($provider);
        }
    }

    public function boot(): void
    {
        Artisan::command('platform:cache', function (): int {
            $root = base_path();
            $data = FeatureCatalog::scan($root);
            return file_put_contents(FeatureCatalog::cachePath($root), '<?php return '.var_export($data, true).';') === false ? 1 : 0;
        });
        Artisan::command('platform:clear', function (): int {
            $path = FeatureCatalog::cachePath(base_path());
            return is_file($path) && ! unlink($path) ? 1 : 0;
        });
        $this->optimizes(optimize: 'platform:cache', clear: 'platform:clear', key: 'platform');
    }
}
PHP
cat > app/Platform/FeatureModule.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Platform;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
abstract class FeatureModule extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(dirname((string) new ReflectionClass($this)->getFileName()).'/Routes/web.php');
    }
}
PHP
printf '%s\n' '{"schema":1,"name":"Greeting","owns":{"table:greetings":["App\\Features\\Greeting\\Actions\\RecordGreeting"]}}' > app/Features/Greeting/feature.json
cat > app/Features/Greeting/FeatureServiceProvider.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting;
use App\Platform\FeatureModule;
final class FeatureServiceProvider extends FeatureModule {}
PHP
cat > app/Features/Greeting/Api/Message.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Api;
final readonly class Message
{
    public function __construct(public string $text) {}
}
PHP
cat > app/Features/Greeting/Actions/Greet.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
use App\Features\Greeting\Api\Message;
final readonly class Greet
{
    public function handle(): Message
    {
        return new Message('Hello Dune');
    }
}
PHP
cat > app/Features/Greeting/EntryPoints/Http/GreetController.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\EntryPoints\Http;
use App\Features\Greeting\Actions\Greet;
use Illuminate\Http\JsonResponse;
final readonly class GreetController
{
    public function __invoke(Greet $greet): JsonResponse
    {
        return response()->json(['message' => $greet->handle()->text]);
    }
}
PHP
cat > app/Features/Greeting/Routes/web.php <<'PHP'
<?php
declare(strict_types=1);
use App\Features\Greeting\EntryPoints\Http\GreetController;
use Illuminate\Support\Facades\Route;
Route::middleware(['web'])->prefix('greeting')->name('greeting.')->group(function (): void {
    Route::get('/', GreetController::class)->name('show');
});
PHP
cat > database/migrations/2026_01_01_000000_create_greetings_table.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('greetings', function (Blueprint $table): void {
            $table->id();
            $table->string('message');
        });
    }
};
PHP
cat > app/Features/Greeting/Actions/RecordGreeting.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
final readonly class RecordGreeting
{
    public function __construct(private ConnectionInterface $db) {}
    public function handle(string $message, bool $fail = false): void
    {
        $this->db->transaction(function () use ($message, $fail): void {
            $this->db->table('greetings')->insert(['message' => $message]);
            if ($fail) {
                throw new RuntimeException('Deliberate rollback');
            }
        });
    }
}
PHP
cat > tests/GreetingPersistenceTest.php <<'PHP'
<?php
declare(strict_types=1);
use App\Features\Greeting\Actions\RecordGreeting;
use Illuminate\Support\Facades\DB;
uses(Tests\TestCase::class);
it('commits owned writes and rolls back failed action transactions on PostgreSQL 19', function (): void {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
    $version = (int) DB::scalar("select current_setting('server_version_num')");
    expect(intdiv($version, 10000))->toBe(19);
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $writer = $this->app->make(RecordGreeting::class);
    $nonce = bin2hex(random_bytes(8));
    $committed = 'committed-'.$nonce;
    $rolledBack = 'rolled-back-'.$nonce;
    try {
        $writer->handle($committed);
        expect(fn () => $writer->handle($rolledBack, true))->toThrow(RuntimeException::class, 'Deliberate rollback');
        expect(DB::table('greetings')->whereIn('message', [$committed, $rolledBack])->pluck('message')->all())->toBe([$committed]);
    } finally {
        DB::table('greetings')->whereIn('message', [$committed, $rolledBack])->delete();
    }
});
PHP
cat > tests/TestCase.php <<'PHP'
<?php
declare(strict_types=1);
namespace Tests;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
abstract class TestCase extends BaseTestCase {}
PHP
cat > tests/GreetingTest.php <<'PHP'
<?php
declare(strict_types=1);
uses(Tests\TestCase::class);
it('boots a real Laravel feature through its public route', function (): void {
    $this->getJson('/greeting')->assertOk()->assertExactJson(['message' => 'Hello Dune']);
});
PHP
cat > phpunit.xml <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Consumer"><directory>tests</directory></testsuite></testsuites>
    <php><env name="DB_DATABASE" value="dune_consumer_test" force="true"/><server name="DB_DATABASE" value="dune_consumer_test"/></php>
</phpunit>
XML
export APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=dune_consumer_test DB_USERNAME=dune DB_PASSWORD=dune-test
cat > verify/feature-map/greeting.md <<'MD'
# Greeting

## Sub-features
Public greeting.

## How to get to it (user POV)
Open /greeting.

## Driving it with Pest
Preconditions:
Application installed.
Run the greeting test.

## Gotchas
No authentication required.
MD
touch .env
composer install --no-interaction --prefer-dist
vendor/bin/dune install
grep -F 'image: postgres:19' .github/workflows/dune.yml
grep -F 'Verify PostgreSQL major version' .github/workflows/dune.yml
grep -F "POSTGRES_DB: 'dune_consumer_test'" .github/workflows/dune.yml
grep -F "DB_DATABASE: 'dune_consumer_test'" .github/workflows/dune.yml
grep -F "DB_URL: ''" .github/workflows/dune.yml
cp phpunit.xml phpunit.xml.saved
php -r '$file = "phpunit.xml"; file_put_contents($file, str_replace("</php>", "<server name=\"DB_HOST\" value=\"external.example\"/></php>", file_get_contents($file)));'
if vendor/bin/dune install --dry-run > unsafe-database.log 2>&1; then
    echo "Dune accepted a forced external database host" >&2
    exit 1
fi
grep -F 'Forced DB_HOST conflicts' unsafe-database.log
mv phpunit.xml.saved phpunit.xml
grep -F 'Generate disposable application key' .github/workflows/dune.yml
key_check="$(sed -n '/^      - name: Generate disposable application key$/{n;s/^        run: //;p;}' .github/workflows/dune.yml)"
test -n "$key_check"
key_file="$(mktemp)"
GITHUB_ENV="$key_file" bash -e -c "$key_check"
php -r '$key = trim(file_get_contents($argv[1])); if (!str_starts_with($key, "APP_KEY=base64:") || strlen((string) base64_decode(substr($key, 15), true)) !== 32) { exit(1); }' "$key_file"
export APP_KEY="$(sed 's/^APP_KEY=//' "$key_file")"
rm "$key_file"
version_check="$(sed -n '/^      - name: Verify PostgreSQL major version$/{n;n;s/^          //;p;}' .github/workflows/dune.yml)"
test -n "$version_check"
bash -e -c "$version_check" | grep -E '^PostgreSQL 19[0-9]{4}$'
find bootstrap/cache -type f -name '*.php' -exec sha256sum {} + | sort > cache-before.txt
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
find bootstrap/cache -type f -name '*.php' -exec sha256sum {} + | sort > cache-after.txt
diff -u cache-before.txt cache-after.txt
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune verify:map
composer ci

mkdir -p app/Features/Greeting/Queries
cat > app/Features/Greeting/Queries/BadWrite.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Queries;
use Illuminate\Database\ConnectionInterface;
final readonly class BadWrite
{
    public function handle(ConnectionInterface $db): void
    {
        $db->table('greetings')->delete();
    }
}
PHP
if vendor/bin/dune analyse > unauthorized-write.log 2>&1; then
    echo "Dune accepted a non-owning PostgreSQL write" >&2
    exit 1
fi
grep -F 'architecture.writeOwner' unauthorized-write.log
rm app/Features/Greeting/Queries/BadWrite.php

cat > bootstrap/bad.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
DB::table('greetings')->delete();
PHP
if vendor/bin/dune analyse > bootstrap-write.log 2>&1; then
    echo "Dune accepted a bootstrap database write" >&2
    exit 1
fi
grep -F 'architecture.writeOwner' bootstrap-write.log
rm bootstrap/bad.php

cat > tests/RuntimeSkipTest.php <<'PHP'
<?php
declare(strict_types=1);
namespace Tests;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
final class RuntimeSkipTest extends TestCase
{
    #[RequiresPhp('>= 99.0')]
    public function testRuntimeSkip(): void
    {
        self::assertTrue(true);
    }
}
PHP
if vendor/bin/dune tests > skipped.log 2>&1; then
    echo "Dune accepted a runtime-skipped test" >&2
    exit 1
fi
grep -i 'skipped' skipped.log
if grep -E '[1-9][0-9]* failed' skipped.log; then
    echo "Unexpected failure in the skip-only negative control" >&2
    exit 1
fi
rm tests/RuntimeSkipTest.php

vendor/bin/dune routes:snapshot > before.json
vendor/bin/dune cache:check > cache-comparison.json
grep -F '"same": true' cache-comparison.json
vendor/bin/dune routes:snapshot > after.json
vendor/bin/dune routes:compare before.json after.json
test ! -e bootstrap/cache/platform.php
php artisan platform:cache
mv app/Features/Greeting/feature.json app/Features/Greeting/feature.json.hidden
php artisan route:list --json > platform-cached.json
mv app/Features/Greeting/feature.json.hidden app/Features/Greeting/feature.json
vendor/bin/dune routes:compare before.json platform-cached.json
php artisan platform:clear
php artisan optimize
test -f bootstrap/cache/platform.php
php artisan route:list --json > optimized.json
vendor/bin/dune routes:compare before.json optimized.json
php artisan optimize:clear
test ! -e bootstrap/cache/platform.php

printf '%s\n' '{"agents":["codex"],"guidelines":true,"skills":["dune-development"],"packages":["aiarmada/dune"],"cloud":false}' > boost.json
APP_ENV=local APP_DEBUG=true php artisan boost:install --guidelines --skills --no-interaction
grep -F 'vendor/bin/dune rules' AGENTS.md
test -f .agents/skills/dune-development/SKILL.md

cat > app/Features/Greeting/Actions/Bad.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
final readonly class Bad
{
    public function run(): void
    {
        sleep(1);
    }
}
PHP
if vendor/bin/dune architecture > violation.log 2>&1; then
    echo "Dune accepted a deliberate consumer architecture violation" >&2
    exit 1
fi
grep -F '[banned-footgun]' violation.log
rm app/Features/Greeting/Actions/Bad.php
printf '\n# unauthorized change\n' >> .dune/phpstan.neon
if vendor/bin/dune doctor > drift.log 2>&1; then
    echo "Dune accepted modified mandatory analysis configuration" >&2
    exit 1
fi
grep -F '.dune/phpstan.neon' drift.log
