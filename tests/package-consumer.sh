#!/usr/bin/env bash
set -euo pipefail

package="$(cd "$(dirname "$0")/.." && pwd)"
consumer="$(mktemp -d)"
trap 'rm -rf "$consumer"' EXIT
cd "$consumer"

mkdir -p src/Actions src/Data tests bootstrap packages/ledger/src/{Platform,Features/Billing/{Actions,Api,Models}}
printf '%s\n' '<?php declare(strict_types=1); return [];' > bootstrap/providers.php

cat > composer.json <<'JSON'
{
    "name": "example/quotes",
    "require": {
        "php": "^8.6",
        "spatie/laravel-package-tools": "^1.0",
        "example/ledger": "dev-main"
    },
    "require-dev": {
        "aiarmada/dune": "dev-main",
        "orchestra/testbench": "^11.0"
    },
    "repositories": [
        {"type":"path","url":"packages/ledger","options":{"symlink":true,"versions":{"example/ledger":"dev-main"}}}
    ],
    "autoload": {"psr-4": {"Example\\Quotes\\": "src/"}},
    "autoload-dev": {"psr-4": {"Tests\\": "tests/"}},
    "extra": {"laravel": {"providers": ["Example\\Quotes\\QuotesServiceProvider"]}},
    "config": {"allow-plugins": {"pestphp/pest-plugin": true}},
    "scripts": {"test": ["@test:pest"], "test:pest": "pest --parallel", "dune:prepare": "@php -r \"file_put_contents('prepare-marker', 'ready');\"", "ci": "@php -r \"file_put_contents('ci-marker', 'done');\""}
}
JSON
composer config repositories.dune "{\"type\":\"path\",\"url\":\"$package\",\"options\":{\"symlink\":false,\"versions\":{\"aiarmada/dune\":\"dev-main\"}}}"
cat > packages/ledger/composer.json <<'JSON'
{
    "name": "example/ledger",
    "require": {"php":"^8.6","spatie/laravel-package-tools":"^1.0"},
    "autoload": {"psr-4":{"Example\\Ledger\\":"src/","Example\\Ledger\\Database\\Factories\\":"database/factories/"}},
    "extra":{"laravel":{"providers":["Example\\Ledger\\LedgerServiceProvider"]}}
}
JSON
mkdir -p packages/ledger/database/factories packages/ledger/config
cat > packages/ledger/config/ledger.php <<'PHP'
<?php
declare(strict_types=1);
return ['currency' => env('DUNE_LEDGER_CURRENCY', 'MYR')];
PHP
cat > packages/ledger/database/factories/FeeFactory.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Database\Factories;
final class FeeFactory
{
    /** @return array{subtotal: int} */
    public function definition(): array
    {
        return ['subtotal' => 1000];
    }
}
PHP
cat > packages/ledger/src/LedgerServiceProvider.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger;
use Example\Ledger\Platform\FeatureCatalog;
use Example\Ledger\Platform\FeatureModule;
use Example\Ledger\Platform\ExtensionRegistry;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
final class LedgerServiceProvider extends PackageServiceProvider
{
    /** @var list<FeatureModule> */
    private array $modules = [];

    public function configurePackage(Package $package): void
    {
        $package->name('dune-ledger');
    }
    public function packageRegistered(): void
    {
        $catalog = FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
        $this->app->singleton(ExtensionRegistry::class, fn (Application $app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));
        foreach (array_keys($catalog['features']) as $feature) {
            $module = __NAMESPACE__.'\\Features\\'.$feature.'\\FeatureModule';
            if (! is_subclass_of($module, FeatureModule::class)) {
                throw new RuntimeException('Invalid module.');
            }
            $instance = new $module;
            $instance->register($this->app);
            $this->modules[] = $instance;
        }
    }

    public function packageBooted(): void
    {
        foreach ($this->modules as $module) {
            $module->boot($this->app);
        }
    }
}
PHP
printf '%s\n' '{"schema":1,"name":"Billing","owns":{"table:ledger_entries":["Example\\Ledger\\Features\\Billing\\Actions\\RecordEntry","Example\\Ledger\\Features\\Billing\\Actions\\DeleteEntry"],"table:archived_entries":["Example\\Ledger\\Features\\Billing\\Actions\\RecordEntry","Example\\Ledger\\Features\\Billing\\Actions\\DeleteEntry"]}}' > packages/ledger/src/Features/Billing/feature.json
cat > packages/ledger/src/Features/Billing/Api/Fee.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Features\Billing\Api;
interface Fee
{
    public function calculate(int $subtotal): int;
}
PHP
cat > packages/ledger/src/Features/Billing/Actions/CalculateFee.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Features\Billing\Actions;
use Example\Ledger\Features\Billing\Api\Fee;
final readonly class CalculateFee implements Fee
{
    public function calculate(int $subtotal): int
    {
        return intdiv($subtotal * 5, 100);
    }
}
PHP
cat > packages/ledger/src/Features/Billing/Models/Entry.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Features\Billing\Models;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
final class Entry extends Model
{
    public $timestamps = false;
    protected $fillable = ['owner_id', 'amount'];
    public function getTable(): string
    {
        return match (config('ledger.table', 'ledger_entries')) {
            'ledger_entries' => 'ledger_entries',
            'archived_entries' => 'archived_entries',
            default => throw new RuntimeException('Unsupported ledger table.'),
        };
    }
}
PHP
cat > packages/ledger/src/Features/Billing/Actions/RecordEntry.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Features\Billing\Actions;
use Example\Ledger\Features\Billing\Models\Entry;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;
final readonly class RecordEntry
{
    public function __construct(private Connection $db) {}
    public function handle(int $ownerId, int $amount): void
    {
        $name = $this->db->getName() ?? throw new LogicException('A named connection is required.');
        $entry = new Entry(['owner_id' => $ownerId, 'amount' => $amount]);
        $entry->setConnection($name);
        if ($entry->getConnection() !== $this->db) {
            throw new LogicException('Entry requires the same resolved connection.');
        }
        $this->db->transaction(function () use ($entry): void {
            if (! $entry->saveQuietly()) {
                throw new RuntimeException('Entry creation failed.');
            }
        });
    }
}
PHP
cat > packages/ledger/src/Features/Billing/Actions/DeleteEntry.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Features\Billing\Actions;
use Example\Ledger\Features\Billing\Models\Entry;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;
final readonly class DeleteEntry
{
    public function __construct(private Connection $db) {}
    public function handle(int $ownerId, int $entryId): void
    {
        $name = $this->db->getName() ?? throw new LogicException('A named connection is required.');
        $model = new Entry;
        $model->setConnection($name);
        if ($model->getConnection() !== $this->db) {
            throw new LogicException('Entry requires the same resolved connection.');
        }
        $this->db->transaction(function () use ($model, $ownerId, $entryId): void {
            $entry = $model->newQuery()->where('owner_id', $ownerId)->whereKey($entryId)->lockForUpdate()->firstOrFail();
            if ($entry->deleteQuietly() !== true) {
                throw new RuntimeException('Entry deletion failed.');
            }
        });
    }
}
PHP
cat > packages/ledger/src/Features/Billing/FeatureModule.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Ledger\Features\Billing;
use Example\Ledger\Features\Billing\Actions\CalculateFee;
use Example\Ledger\Features\Billing\Api\Fee;
use Example\Ledger\Platform\FeatureModule as Module;
use Illuminate\Contracts\Foundation\Application;
final class FeatureModule implements Module
{
    public function register(Application $app): void
    {
        $app->bind(Fee::class, CalculateFee::class);
    }

    public function boot(Application $app): void {}
}
PHP
cat > src/QuotesServiceProvider.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Quotes;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
final class QuotesServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('dune-quotes');
    }
}
PHP
cat > src/Data/Quote.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Quotes\Data;
final readonly class Quote
{
    public function __construct(public int $total) {}
}
PHP
cat > src/Actions/GetQuote.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Quotes\Actions;
use Example\Ledger\Features\Billing\Api\Fee;
use Example\Quotes\Data\Quote;
final readonly class GetQuote
{
    public function __construct(private Fee $fee) {}
    public function handle(int $subtotal): Quote
    {
        return new Quote($subtotal + $this->fee->calculate($subtotal));
    }
}
PHP
cat > tests/TestCase.php <<'PHP'
<?php
declare(strict_types=1);
namespace Tests;
use Orchestra\Testbench\TestCase as BaseTestCase;
abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            \Example\Ledger\LedgerServiceProvider::class,
            \Example\Quotes\QuotesServiceProvider::class,
        ];
    }
}
PHP
cat > tests/QuoteTest.php <<'PHP'
<?php
declare(strict_types=1);
use Example\Quotes\Actions\GetQuote;
uses(Tests\TestCase::class);
it('resolves a package action through a discovered modular dependency', function (): void {
    expect($this->app->make(GetQuote::class)->handle(1000)->total)->toBe(1050);
});
PHP
cat > tests/PackagePersistenceTest.php <<'PHP'
<?php
declare(strict_types=1);
use Example\Ledger\Features\Billing\Actions\DeleteEntry;
use Example\Ledger\Features\Billing\Actions\RecordEntry;
use Example\Ledger\Features\Billing\Models\Entry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
uses(Tests\TestCase::class);
it('preserves finite package table mappings and owner-scoped quiet writes on the configured PostgreSQL connection', function (): void {
    $name = 'dune_ledger_fixture';
    $prefix = 'ledger_'.bin2hex(random_bytes(4)).'_';
    config(['database.connections.'.$name => [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => 'dune_consumer_test',
        'username' => 'dune',
        'password' => 'dune-test',
        'prefix' => $prefix,
        'search_path' => 'public',
    ]]);
    $db = DB::connection($name);
    $schema = Schema::connection($name);
    try {
        expect($db->getDriverName())->toBe('pgsql')
            ->and(intdiv((int) $db->scalar("select current_setting('server_version_num')"), 10000))->toBe(19)
            ->and($db->getTablePrefix())->toBe($prefix);
        foreach (['ledger_entries', 'archived_entries'] as $table) {
            $schema->create($table, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('owner_id');
                $table->integer('amount');
            });
        }
        $record = new RecordEntry($db);
        $delete = new DeleteEntry($db);
        foreach (['ledger_entries', 'archived_entries'] as $table) {
            config(['ledger.table' => $table]);
            expect((new Entry)->getTable())->toBe($table);
            $record->handle(10, 100);
            $id = (int) $db->table($table)->where('owner_id', 10)->value('id');
            expect(fn () => $delete->handle(20, $id))->toThrow(ModelNotFoundException::class)
                ->and($db->transactionLevel())->toBe(0)
                ->and($db->table($table)->where('id', $id)->value('amount'))->toBe(100);
            expect(fn () => (new RecordEntry(clone $db))->handle(10, 200))->toThrow(LogicException::class, 'same resolved connection')
                ->and($db->table($table)->count())->toBe(1);
            expect(fn () => (new DeleteEntry(clone $db))->handle(10, $id))->toThrow(LogicException::class, 'same resolved connection')
                ->and($db->table($table)->count())->toBe(1);
            $delete->handle(10, $id);
            expect($db->table($table)->count())->toBe(0);
        }
        config(['ledger.table' => 'undeclared_entries']);
        expect(fn () => $record->handle(10, 100))->toThrow(RuntimeException::class, 'Unsupported ledger table.')
            ->and($db->transactionLevel())->toBe(0)
            ->and($db->table('ledger_entries')->count())->toBe(0)
            ->and($db->table('archived_entries')->count())->toBe(0);
    } finally {
        $schema->dropIfExists('archived_entries');
        $schema->dropIfExists('ledger_entries');
        DB::purge($name);
    }
});
PHP
cat > phpunit.xml <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Package"><directory>tests</directory></testsuite></testsuites>
</phpunit>
XML

ln -s vendor/bin/testbench artisan
composer install --no-interaction --prefer-dist
vendor/bin/dune scaffold:package packages/ledger/src
test ! -f packages/ledger/src/Platform/FeatureCatalog.php
vendor/bin/dune scaffold:package packages/ledger/src --apply
vendor/bin/dune install
test -f .agents/skills/dune-development/SKILL.md
grep -F 'vendor/bin/dune rules' AGENTS.md
php -r '$scripts = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR)["scripts"]; if ($scripts["test"] !== ["Composer\\Config::disableProcessTimeout", "@dune:check", "@dune:tests"] || $scripts["test:pest"] !== "pest --parallel") { exit(1); }'
grep -F 'image: postgres:19' .github/workflows/dune.yml
grep -F '%currentWorkingDirectory%/packages/ledger/config' .dune/phpstan.neon
grep -F 'Verify PostgreSQL major version' .github/workflows/dune.yml
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune ci:prepare
test "$(cat prepare-marker)" = ready
mkdir bootstrap/cache
printf '%s\n' '<?php return array();' > bootstrap/cache/generated.php
vendor/bin/dune doctor
before_cache="$(sha256sum bootstrap/cache/generated.php)"
composer ci
test "$(sha256sum bootstrap/cache/generated.php)" = "$before_cache"
test "$(cat ci-marker)" = done

mkdir -p packages/ledger/tests
cat > packages/ledger/tests/FeeTest.php <<'PHP'
<?php
declare(strict_types=1);
use Example\Ledger\Features\Billing\Actions\CalculateFee;
it('executes the modular package fee test', function (int $subtotal, int $fee): void {
    expect(new CalculateFee()->calculate($subtotal))->toBe($fee);
})->with([[1000, 50], 'named' => [100, 5]]);
PHP
if vendor/bin/dune tests > omitted-test.log 2>&1; then
    echo "Dune accepted a suite that omitted package tests" >&2
    exit 1
fi
grep -F 'packages/ledger/tests/FeeTest.php: [test-discovery]' omitted-test.log
php -r '
$file = "phpunit.xml";
$content = str_replace("</testsuites>", "<testsuite name=\"Ledger\"><directory>packages/ledger/tests</directory></testsuite></testsuites>", file_get_contents($file));
file_put_contents($file, $content);
'
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune sync
vendor/bin/dune doctor
rm ci-marker
composer ci
test "$(cat ci-marker)" = done

DUNE_TEST_PROCESSES=2 vendor/bin/dune tests
DUNE_TEST_PROCESSES=auto vendor/bin/dune tests
php -r '$file = "composer.json"; $manifest = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR); $manifest["extra"]["dune"]["ci"] = "external"; file_put_contents($file, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));'
rm .github/workflows/dune.yml
vendor/bin/dune sync
vendor/bin/dune doctor
test ! -e .github/workflows/dune.yml
vendor/bin/dune tests:discover discovery-evidence
DUNE_TEST_PROCESSES=2 vendor/bin/dune tests:shard discovery-evidence 1/2 shard-one
DUNE_TEST_PROCESSES=2 vendor/bin/dune tests:shard discovery-evidence 2/2 shard-two
vendor/bin/dune tests:reconcile discovery-evidence shard-one shard-two
if vendor/bin/dune tests:reconcile discovery-evidence shard-one > missing-shard.log 2>&1; then
    echo "Dune accepted missing shard evidence" >&2
    exit 1
fi
grep -F '[test-execution]' missing-shard.log
cp shard-two/receipt.json shard-two/receipt.saved
php -r '$path = "shard-two/receipt.json"; $receipt = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR); $receipt["status"] = 1; file_put_contents($path, json_encode($receipt, JSON_THROW_ON_ERROR));'
if vendor/bin/dune tests:reconcile discovery-evidence shard-one shard-two > failed-shard.log 2>&1; then
    echo "Dune accepted failed shard evidence" >&2
    exit 1
fi
grep -F 'Failed shard execution' failed-shard.log
mv shard-two/receipt.saved shard-two/receipt.json
printf '\n' >> shard-two/junit.xml
if vendor/bin/dune tests:reconcile discovery-evidence shard-one shard-two > changed-shard.log 2>&1; then
    echo "Dune accepted modified shard evidence" >&2
    exit 1
fi
grep -F 'digest mismatch' changed-shard.log
cp phpunit.xml phpunit.xml.saved
php -r '$file = "phpunit.xml"; file_put_contents($file, str_replace("</phpunit>", "<groups><exclude><group>omitted</group></exclude></groups></phpunit>", file_get_contents($file)));'
if vendor/bin/dune tests > group-selection.log 2>&1; then
    echo "Dune accepted a filtered mandatory test configuration" >&2
    exit 1
fi
grep -F '[test-selection]' group-selection.log
mv phpunit.xml.saved phpunit.xml
if DUNE_TEST_PROCESSES=0 vendor/bin/dune tests > invalid-workers.log 2>&1; then
    echo "Dune accepted an invalid worker count" >&2
    exit 1
fi
grep -F 'DUNE_TEST_PROCESSES must be an integer' invalid-workers.log

for status in skipped incomplete risky; do
    case "$status" in
        skipped) body='self::markTestSkipped("parallel negative control");' ;;
        incomplete) body='self::markTestIncomplete("parallel negative control");' ;;
        risky) body='strlen("parallel negative control");' ;;
    esac
    cat > tests/ParallelFailureTest.php <<PHP
<?php
declare(strict_types=1);
namespace Tests;
use PHPUnit\\Framework\\TestCase;
final class ParallelFailureTest extends TestCase
{
    public function testNegativeControl(): void
    {
        $body
    }
}
PHP
    if DUNE_TEST_PROCESSES=2 vendor/bin/dune tests > "parallel-$status.log" 2>&1; then
        echo "Parallel Dune accepted a $status test" >&2
        exit 1
    fi
    grep -i "$status" "parallel-$status.log"
    if grep -F '[test-discovery]' "parallel-$status.log"; then
        echo "Parallel negative control did not reach test execution" >&2
        exit 1
    fi
    rm tests/ParallelFailureTest.php
done

find packages/ledger/src/Platform -type f -name '*.php' -print0 | sort -z | xargs -0 sha256sum > package-platform-before-sync.txt
sha256sum packages/ledger/src/Features/Billing/feature.json packages/ledger/src/Features/Billing/FeatureModule.php packages/ledger/src/LedgerServiceProvider.php > package-feature-before-sync.txt
vendor/bin/dune scaffold:sync packages/ledger/src
sha256sum -c package-platform-before-sync.txt
vendor/bin/dune scaffold:sync packages/ledger/src --apply
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
sha256sum -c package-platform-before-sync.txt
sha256sum -c package-feature-before-sync.txt
vendor/bin/dune check

vendor/bin/dune inventory > inventory.json
vendor/bin/dune inventory table:ledger_entries > resource.json
php -r '
$row = json_decode(file_get_contents("resource.json"), true, 512, JSON_THROW_ON_ERROR);
if ($row["feature"] !== "Example\\Ledger\\Features\\Billing" || $row["manifest"] !== "packages/ledger/src/Features/Billing/feature.json" || $row["writers"] !== ["Example\\Ledger\\Features\\Billing\\Actions\\DeleteEntry", "Example\\Ledger\\Features\\Billing\\Actions\\RecordEntry"]) {
    exit(1);
}
'
php -r '
$rows = json_decode(file_get_contents("inventory.json"), true, 512, JSON_THROW_ON_ERROR);
if (count($rows) !== 2 || count(array_filter($rows, static fn ($row) => $row["modular"])) !== 1) {
    exit(1);
}
'
cat > src/Actions/Bad.php <<'PHP'
<?php
declare(strict_types=1);
namespace Example\Quotes\Actions;
use Example\Ledger\Features\Billing\Actions\CalculateFee;
final readonly class Bad
{
    public function __construct(private CalculateFee $fee) {}
}
PHP
if vendor/bin/dune architecture > violation.log 2>&1; then
    echo "Dune accepted a private modular dependency" >&2
    exit 1
fi
grep -F 'Cross-package feature access' violation.log
rm src/Actions/Bad.php

mkdir -p host/{app,bootstrap/cache,config,routes,tests,database/factories,database/seeders,storage/framework/cache,storage/framework/sessions,storage/framework/views,storage/logs}
cat > host/composer.json <<'JSON'
{"name":"example/host","require":{"php":"^8.6","laravel/framework":"^13.0"},"autoload":{"psr-4":{"App\\":"app/"}}}
JSON
cat > host/artisan <<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
PHP
cat > host/bootstrap/app.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Foundation\Application;
return Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php')->withMiddleware()->withExceptions()->create();
PHP
printf '<?php\n\ndeclare(strict_types=1);\n' > host/routes/web.php
printf '%s\n' '<?php declare(strict_types=1); return [App\Platform\PlatformServiceProvider::class];' > host/bootstrap/providers.php
ln -s ../vendor host/vendor
php -r '$file = "composer.json"; $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR); $data["extra"]["dune"]["application"] = "host"; $data["autoload"]["psr-4"]["App\\"] = "host/app/"; $data["autoload"]["psr-4"]["Database\\Factories\\"] = "host/database/factories/"; $data["autoload"]["psr-4"]["Database\\Seeders\\"] = "host/database/seeders/"; file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));'
vendor/bin/dune scaffold:app --apply
vendor/bin/dune scaffold:feature host/app Greeting --apply
mkdir -p host/app/Features/Greeting/Routes
cat > host/app/Features/Greeting/Routes/web.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Support\Facades\Route;
Route::middleware(['web'])->prefix('greeting')->name('greeting.')->group(function (): void {
    Route::get('/', static fn (): string => 'Hello host')->name('show');
});
PHP
cat > host/tests/HostTest.php <<'PHP'
<?php
declare(strict_types=1);
it('discovers the explicitly configured nested host', function (): void {
    expect(is_file(dirname(__DIR__).'/app/Features/Greeting/feature.json'))->toBeTrue();
});
PHP
php -r '$file = "phpunit.xml"; file_put_contents($file, str_replace("</testsuites>", "<testsuite name=\"Host\"><directory>host/tests</directory></testsuite></testsuites>", file_get_contents($file)));'
composer dump-autoload --no-interaction
export APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
vendor/bin/dune sync
vendor/bin/dune format
vendor/bin/dune refactor
vendor/bin/dune format
vendor/bin/dune doctor
vendor/bin/dune inventory > host-inventory.json
php -r '$rows = json_decode(file_get_contents("host-inventory.json"), true, 512, JSON_THROW_ON_ERROR); if (count($rows) !== 3 || !in_array("host/app", array_column($rows, "path"), true)) { exit(1); }'
vendor/bin/dune architecture
vendor/bin/dune tests
vendor/bin/dune routes:snapshot > host-routes.json
grep -F 'greeting.show' host-routes.json
vendor/bin/dune cache:check
test ! -e host/bootstrap/cache/platform.php
echo 'Testbench monorepo and nested Laravel host consumer passed.'

# Install the same focused and modular packages in an independent production host.
# Simulate published stable versions in isolated package copies, without dev vendor trees.
mkdir -p runtime-packages/{quotes,ledger}
cp -a src runtime-packages/quotes/
cp -a packages/ledger/src packages/ledger/config packages/ledger/database runtime-packages/ledger/
php -r '
$quotes = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
$ledger = json_decode(file_get_contents("packages/ledger/composer.json"), true, 512, JSON_THROW_ON_ERROR);
$quotes["require"]["example/ledger"] = "1.0.0";
$quotes["autoload"] = ["psr-4" => ["Example\\Quotes\\" => "src/"]];
foreach (["quotes" => $quotes, "ledger" => $ledger] as $name => $manifest) {
    file_put_contents("runtime-packages/".$name."/composer.json", json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}
'
mkdir -p runtime-host/{bootstrap/cache,storage/framework/cache,storage/framework/sessions,storage/framework/views,storage/logs}
cd runtime-host
cat > composer.json <<'JSON'
{
    "name": "example/runtime-host",
    "require": {
        "php": "^8.6",
        "laravel/framework": "^13.0",
        "example/quotes": "1.0.0"
    },
    "repositories": [
        {"type":"path","url":"../runtime-packages/quotes","options":{"symlink":false,"versions":{"example/quotes":"1.0.0"}}},
        {"type":"path","url":"../runtime-packages/ledger","options":{"symlink":false,"versions":{"example/ledger":"1.0.0"}}}
    ]
}
JSON
printf '%s\n' '<?php declare(strict_types=1); return [];' > bootstrap/providers.php
APP_ENV=production composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --classmap-authoritative
test ! -e vendor/aiarmada/dune
test ! -e vendor/bin/dune
test ! -e vendor/laravel/boost
test ! -e vendor/orchestra/testbench
cat > runtime-proof.php <<'PHP'
<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use Example\Ledger\Features\Billing\Actions\DeleteEntry;
use Example\Ledger\Features\Billing\Actions\RecordEntry;
use Example\Quotes\Actions\GetQuote;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/vendor/autoload.php';
$app = Application::configure(basePath: __DIR__)->withExceptions()->create();
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('production')
    || InstalledVersions::isInstalled('aiarmada/dune')
    || InstalledVersions::isInstalled('laravel/boost')
    || InstalledVersions::isInstalled('orchestra/testbench')
    || ! InstalledVersions::isInstalled('example/quotes')
    || ! InstalledVersions::isInstalled('example/ledger')
    || class_exists(AIArmada\Dune\Project::class)
    || $app->make(GetQuote::class)->handle(1000)->total !== 1050) {
    throw new RuntimeException('Production package discovery or dependency isolation failed.');
}

$name = 'dune_runtime_package_fixture';
$app['config']->set('database.connections.'.$name, [
    'driver' => 'pgsql',
    'host' => '127.0.0.1',
    'port' => 5432,
    'database' => 'dune_consumer_test',
    'username' => 'dune',
    'password' => 'dune-test',
    'prefix' => 'runtime_'.bin2hex(random_bytes(4)).'_',
    'search_path' => 'public',
]);
$db = DB::connection($name);
$schema = Schema::connection($name);
try {
    if ($db->getDriverName() !== 'pgsql' || intdiv((int) $db->scalar("select current_setting('server_version_num')"), 10000) !== 19) {
        throw new RuntimeException('Expected PostgreSQL 19 in production consumer fixture.');
    }
    $app['config']->set('ledger.table', 'ledger_entries');
    $schema->create('ledger_entries', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('owner_id');
        $table->integer('amount');
    });
    new RecordEntry($db)->handle(10, 100);
    $id = (int) $db->table('ledger_entries')->where('owner_id', 10)->value('id');
    if ($id < 1 || (int) $db->table('ledger_entries')->where('id', $id)->value('amount') !== 100) {
        throw new RuntimeException('Production package write failed.');
    }
    new DeleteEntry($db)->handle(10, $id);
    if ($db->table('ledger_entries')->count() !== 0 || $db->transactionLevel() !== 0) {
        throw new RuntimeException('Production package deletion failed.');
    }
} finally {
    $schema->dropIfExists('ledger_entries');
    DB::purge($name);
}
PHP
APP_ENV=production php runtime-proof.php
echo 'Independent production Laravel host resolved and executed both packages without Dune, Boost or Testbench.'
