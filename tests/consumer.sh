#!/usr/bin/env bash
set -euo pipefail

package="$(cd "$(dirname "$0")/.." && pwd)"
consumer="$(mktemp -d)"
trap 'rm -rf "$consumer"' EXIT
cd "$consumer"

mkdir -p app/Features/Greeting/{Api,Actions,Models,EntryPoints/Http,Routes} database/migrations app/Platform bootstrap/cache routes tests storage/framework/{cache,sessions,views} storage/logs config verify/feature-map resources/views

cat > composer.json <<'JSON'
{
    "name": "dune/consumer",
    "require": {"php": "^8.6", "laravel/framework": "^13.46.0"},
    "require-dev": {"aiarmada/dune": "dev-main", "larastan/larastan": "^3.16.0", "pestphp/pest": "^5.4.0"},
    "autoload": {"psr-4": {"App\\": "app/"}},
    "autoload-dev": {"psr-4": {"Tests\\": "tests/"}},
    "config": {"allow-plugins": {"pestphp/pest-plugin": true}},
    "scripts": {
        "post-autoload-dump": ["@php artisan package:discover --ansi"],
        "test": "pest",
        "ci": ["@php vendor/bin/dune ci"]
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
cat > app/Features/Greeting/Routes/console.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
Artisan::command('greeting:say', function (): int {
    echo "Hello Console\n";

    return 0;
})->purpose('Emit a greeting from feature console routes.');
Schedule::command('greeting:say')->daily();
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
        Schema::create('greeting_references', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('greeting_id')->index();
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
cat > app/Features/Greeting/Models/Greeting.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Models;
use Illuminate\Database\Eloquent\Model;
final class Greeting extends Model
{
    protected $table = 'greetings';
    public $timestamps = false;
    protected $fillable = ['message'];
}
PHP
cat > app/Features/Greeting/Actions/RenameGreeting.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
use App\Features\Greeting\Models\Greeting;
final readonly class RenameGreeting
{
    public function handle(Greeting $greeting, string $message): void
    {
        $greeting->setAttribute('message', $message);
        if (! $greeting->saveOrFail()) {
            throw new \RuntimeException('Greeting update was cancelled.');
        }
    }
}
PHP
cat > app/Features/Greeting/Models/GreetingReference.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Models;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
final class GreetingReference extends Model
{
    protected $table = 'greeting_references';
    public $timestamps = false;
    protected $fillable = ['greeting_id', 'message'];
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        $id = $this->getAttribute('greeting_id');
        if (! is_int($id) || $id < 1 || ($this->exists && $this->isDirty('greeting_id'))) {
            throw new InvalidArgumentException('Reference identity is invalid or changed.');
        }
        if ($this->exists) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($id, $options): bool {
            $name = $this->getConnection()->getName() ?? throw new LogicException('A named connection is required.');
            $parent = Greeting::on($name)->whereKey($id)->sharedLock()->firstOrFail();
            if ($parent->getConnection() !== $this->getConnection()) {
                throw new LogicException('Reference writes require the same resolved connection.');
            }

            return parent::save($options);
        });
    }
}
PHP
cat > app/Features/Greeting/Actions/AttachGreetingReference.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
use App\Features\Greeting\Models\GreetingReference;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;
final readonly class AttachGreetingReference
{
    public function __construct(private Connection $db) {}
    public function handle(int $id, string $message, bool $quiet = false): void
    {
        $this->db->transaction(function () use ($id, $message, $quiet): void {
            $name = $this->db->getName() ?? throw new LogicException('A named connection is required.');
            $reference = new GreetingReference(['greeting_id' => $id, 'message' => $message]);
            $reference->setConnection($name);
            if ($reference->getConnection() !== $this->db) {
                throw new LogicException('Reference writes require the same resolved connection.');
            }
            if (! ($quiet ? $reference->saveQuietly() : $reference->save())) {
                throw new RuntimeException('Reference creation was cancelled.');
            }
        });
    }
}
PHP
mkdir -p app/Features/Greeting/Api
cat > app/Features/Greeting/Api/GreetingDeleted.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Api;
final readonly class GreetingDeleted
{
    public function __construct(public int $id) {}
}
PHP
cat > app/Features/Greeting/Actions/DeleteGreeting.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
use App\Features\Greeting\Api\GreetingDeleted;
use App\Features\Greeting\Models\Greeting;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;
final readonly class DeleteGreeting
{
    public function __construct(private Connection $db) {}
    public function handle(int $id, bool $quiet = false): void
    {
        $this->db->transaction(function () use ($id, $quiet): void {
            $name = $this->db->getName() ?? throw new LogicException('A named connection is required.');
            $parent = Greeting::on($name)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($parent->getConnection() !== $this->db) {
                throw new LogicException('Deletion requires the same resolved connection.');
            }
            if (($quiet ? $parent->deleteQuietly() : $parent->delete()) !== true) {
                throw new RuntimeException('Greeting deletion was cancelled.');
            }
            $this->db->table('greeting_references')->where('greeting_id', $id)->delete();
            $this->db->afterCommit(static function () use ($id): void {
                event(new GreetingDeleted($id));
            });
        });
    }
}
PHP
cat > tests/GreetingPersistenceTest.php <<'PHP'
<?php
declare(strict_types=1);
use App\Features\Greeting\Actions\RecordGreeting;
use App\Features\Greeting\Actions\RenameGreeting;
use App\Features\Greeting\Models\Greeting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

it('uses one literal owned table across migrations, query builders and Eloquent on a prefixed PostgreSQL connection', function (): void {
    $name = 'dune_prefixed';
    $prefix = 'dune_'.bin2hex(random_bytes(4)).'_';
    $default = DB::getDefaultConnection();
    $configuration = config('database.connections.'.$default);
    expect($configuration)->toBeArray();
    config(['database.connections.'.$name => array_replace($configuration, ['prefix' => $prefix])]);
    $connection = DB::connection($name);
    $physical = $prefix.'greetings';
    try {
        expect($connection->getDriverName())->toBe('pgsql')
            ->and($connection->getTablePrefix())->toBe($prefix)
            ->and((new Greeting)->getTable())->toBe('greetings');
        $this->artisan('migrate', ['--database' => $name, '--force' => true])->assertSuccessful();
        expect(Schema::connection($default)->hasTable($physical))->toBeTrue();
        $prefixedName = $connection->getQueryGrammar()->wrapTable('greetings');
        $unprefixedName = DB::connection($default)->getQueryGrammar()->wrapTable($physical);
        expect($prefixedName)->toBe($unprefixedName);
        $prefixedIdentity = $connection->scalar('select to_regclass(?)::oid', [$prefixedName]);
        $unprefixedIdentity = DB::connection($default)->scalar('select to_regclass(?)::oid', [$unprefixedName]);
        expect($prefixedIdentity)->not->toBeNull()
            ->and($prefixedIdentity)->toBe($unprefixedIdentity);
        (new RecordGreeting($connection))->handle('before');
        $greeting = Greeting::on($name)->where('message', 'before')->sole();
        (new RenameGreeting)->handle($greeting, 'after');
        expect($connection->table('greetings')->pluck('message')->all())->toBe(['after'])
            ->and(DB::connection($default)->table($physical)->pluck('message')->all())->toBe(['after']);
        expect(fn () => (new RecordGreeting($connection))->handle('rollback', true))->toThrow(RuntimeException::class)
            ->and($connection->table('greetings')->count())->toBe(1)
            ->and(DB::getDefaultConnection())->toBe($default);
    } finally {
        Schema::connection($name)->dropIfExists('greeting_references');
        Schema::connection($name)->dropIfExists('greetings');
        Schema::connection($name)->dropIfExists('migrations');
        DB::purge($name);
    }
});
PHP
cat > tests/GreetingLifecycleTest.php <<'PHP'
<?php
declare(strict_types=1);
use App\Features\Greeting\Actions\AttachGreetingReference;
use App\Features\Greeting\Actions\DeleteGreeting;
use App\Features\Greeting\Actions\RecordGreeting;
use App\Features\Greeting\Api\GreetingDeleted;
use App\Features\Greeting\Models\Greeting;
use App\Features\Greeting\Models\GreetingReference;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
uses(Tests\TestCase::class);
it('preserves native event vetoes and quiet operations through declared owning actions', function (): void {
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $db = DB::connection();
    $message = 'lifecycle-'.bin2hex(random_bytes(8));
    (new RecordGreeting($db))->handle($message);
    $id = (int) $db->table('greetings')->where('message', $message)->value('id');
    $attach = new AttachGreetingReference($db);
    $delete = new DeleteGreeting($db);
    try {
        expect(Schema::getForeignKeys('greeting_references'))->toBe([]);
        GreetingReference::creating(static fn (): bool => false);
        expect(fn () => $attach->handle($id, 'veto'))->toThrow(RuntimeException::class, 'Reference creation was cancelled.')
            ->and($db->transactionLevel())->toBe(0)
            ->and($db->table('greeting_references')->where('greeting_id', $id)->count())->toBe(0);
        $attach->handle($id, 'quiet', true);
        Greeting::deleting(static fn (): bool => false);
        expect(fn () => $delete->handle($id))->toThrow(RuntimeException::class, 'Greeting deletion was cancelled.')
            ->and($db->transactionLevel())->toBe(0)
            ->and($db->table('greetings')->where('id', $id)->exists())->toBeTrue()
            ->and($db->table('greeting_references')->where('greeting_id', $id)->count())->toBe(1);
        $delete->handle($id, true);
        expect($db->table('greetings')->where('id', $id)->exists())->toBeFalse()
            ->and($db->table('greeting_references')->where('greeting_id', $id)->exists())->toBeFalse();
        expect(fn () => $attach->handle($id, 'orphan', true))->toThrow(ModelNotFoundException::class);
    } finally {
        $db->table('greeting_references')->where('greeting_id', $id)->delete();
        $db->table('greetings')->where('id', $id)->delete();
    }
});
it('guards ordinary and quiet native model saves without relying on events', function (): void {
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $db = DB::connection();
    $message = 'native-model-'.bin2hex(random_bytes(8));
    (new RecordGreeting($db))->handle($message);
    $id = (int) $db->table('greetings')->where('message', $message)->value('id');

    try {
        GreetingReference::creating(static fn (): bool => false);
        $reference = new GreetingReference(['greeting_id' => $id, 'message' => 'native']);
        expect($reference->save())->toBeFalse()
            ->and($db->transactionLevel())->toBe(0)
            ->and($db->table('greeting_references')->where('greeting_id', $id)->exists())->toBeFalse()
            ->and($reference->saveQuietly())->toBeTrue()
            ->and($db->table('greeting_references')->where('greeting_id', $id)->count())->toBe(1);
        $reference->setAttribute('greeting_id', $id + 1);
        expect(fn () => $reference->saveQuietly())->toThrow(InvalidArgumentException::class);
        (new DeleteGreeting($db))->handle($id, true);
        expect(fn () => (new GreetingReference(['greeting_id' => $id, 'message' => 'orphan']))->saveQuietly())
            ->toThrow(ModelNotFoundException::class)
            ->and($db->transactionLevel())->toBe(0);
    } finally {
        $db->table('greeting_references')->where('greeting_id', $id)->delete();
        $db->table('greetings')->where('id', $id)->delete();
    }
});
it('serializes native quiet reference insertion and deletion across two PostgreSQL connections', function (bool $commit): void {
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $first = DB::connection();
    $name = 'dune_competing';
    config(['database.connections.'.$name => config('database.connections.'.DB::getDefaultConnection())]);
    $second = DB::connection($name);
    $second->statement("SET lock_timeout = '500ms'");
    $message = 'locking-'.bin2hex(random_bytes(8));
    (new RecordGreeting($first))->handle($message);
    $id = (int) $first->table('greetings')->where('message', $message)->value('id');
    $attachSecond = new AttachGreetingReference($second);
    $deleteFirst = new DeleteGreeting($first);
    $deleteSecond = new DeleteGreeting($second);
    $events = [];
    Event::listen(GreetingDeleted::class, static function (GreetingDeleted $event) use (&$events): void {
        $events[] = $event->id;
    });
    try {
        $first->beginTransaction();
        $native = new GreetingReference(['greeting_id' => $id, 'message' => 'initial']);
        $native->setConnection($first->getName());
        expect($native->saveQuietly())->toBeTrue();
        expect(fn () => $deleteSecond->handle($id, true))->toThrow(QueryException::class, '55P03')
            ->and($second->transactionLevel())->toBe(0)
            ->and($second->table('greeting_references')->where('greeting_id', $id)->count())->toBe(0);
        $first->commit();
        $first->beginTransaction();
        $deleteFirst->handle($id, true);
        expect($events)->toBe([]);
        expect(fn () => $attachSecond->handle($id, 'competing', true))->toThrow(QueryException::class, '55P03')
            ->and($second->transactionLevel())->toBe(0);
        if ($commit) {
            $first->commit();
            expect($events)->toBe([$id]);
            expect(fn () => $attachSecond->handle($id, 'orphan', true))->toThrow(ModelNotFoundException::class)
                ->and($second->table('greeting_references')->where('greeting_id', $id)->count())->toBe(0);
        } else {
            $first->rollBack();
            expect($events)->toBe([]);
            $attachSecond->handle($id, 'after rollback', true);
            expect($second->table('greeting_references')->where('greeting_id', $id)->count())->toBe(2);
            $deleteSecond->handle($id, true);
            expect($events)->toBe([$id]);
            expect($second->table('greeting_references')->where('greeting_id', $id)->count())->toBe(0);
        }
        expect($second->table('greetings')->where('id', $id)->exists())->toBeFalse();
    } finally {
        while ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        while ($second->transactionLevel() > 0) {
            $second->rollBack();
        }
        $first->table('greeting_references')->where('greeting_id', $id)->delete();
        $first->table('greetings')->where('id', $id)->delete();
        DB::purge($name);
    }
})->with([true, false]);
PHP
cat > tests/NativeOwnershipEvidenceTest.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
uses(Tests\TestCase::class);
final class NativeTableProbe extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $table = 'dune_owner_probe_a';
    /** @return BelongsToMany<NativeTableProbe, $this> */
    public function links(): BelongsToMany
    {
        return $this->belongsToMany(self::class, config('dune.owner_probe_pivot', 'dune_owner_pivot_a'), 'parent_id', 'related_id');
    }
}
final class ConfiguredTableProbe extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    public function getTable(): string
    {
        return config('dune.owner_probe_table', 'dune_owner_probe_a');
    }
}
final class LiteralTableProbe extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    public function getTable(): string
    {
        return 'dune_owner_probe_a';
    }
}
it('observes native configured table changes and explicit selection without treating defaults as permanent targets', function (): void {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
    try {
        foreach (['dune_owner_probe_a', 'dune_owner_probe_b'] as $table) {
            Schema::create($table, static function (Blueprint $blueprint): void {
                $blueprint->id();
                $blueprint->string('value');
            });
        }
        $native = new NativeTableProbe;
        $native->setTable('dune_owner_probe_b');
        $native->value = 'explicit';
        expect($native->save())->toBeTrue();
        $fixed = new LiteralTableProbe;
        $fixed->setTable('dune_owner_probe_b');
        $fixed->value = 'literal';
        expect($fixed->save())->toBeTrue();
        config(['dune.owner_probe_table' => 'dune_owner_probe_a']);
        $first = new ConfiguredTableProbe;
        $first->value = 'configured-a';
        expect($first->save())->toBeTrue();
        config(['dune.owner_probe_table' => 'dune_owner_probe_b']);
        $second = new ConfiguredTableProbe;
        $second->value = 'configured-b';
        expect($second->save())->toBeTrue()
            ->and(DB::table('dune_owner_probe_a')->orderBy('id')->pluck('value')->all())->toBe(['literal', 'configured-a'])
            ->and(DB::table('dune_owner_probe_b')->orderBy('id')->pluck('value')->all())->toBe(['explicit', 'configured-b']);
        $query = NativeTableProbe::query();
        $query->where('value', 'literal');
        expect($query->update(['value' => 'updated']))->toBe(1)
            ->and(DB::table('dune_owner_probe_a')->where('value', 'updated')->count())->toBe(1)
            ->and(DB::table('dune_owner_probe_b')->where('value', 'updated')->count())->toBe(0);
    } finally {
        config(['dune.owner_probe_table' => null]);
        Schema::dropIfExists('dune_owner_probe_b');
        Schema::dropIfExists('dune_owner_probe_a');
    }
});
it('observes native many to many writes under different runtime pivot configuration', function (): void {
    try {
        Schema::create('dune_owner_probe_a', static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('value');
        });
        foreach (['dune_owner_pivot_a', 'dune_owner_pivot_b'] as $table) {
            Schema::create($table, static function (Blueprint $blueprint): void {
                $blueprint->unsignedBigInteger('parent_id');
                $blueprint->unsignedBigInteger('related_id');
                $blueprint->unique(['parent_id', 'related_id']);
            });
        }
        $parent = NativeTableProbe::create(['value' => 'parent']);
        $related = NativeTableProbe::create(['value' => 'related']);
        config(['dune.owner_probe_pivot' => 'dune_owner_pivot_a']);
        $parent->links()->attach($related->getKey());
        config(['dune.owner_probe_pivot' => 'dune_owner_pivot_b']);
        $parent->links()->sync([$related->getKey()]);
        expect($parent->links()->getTable())->toBe('dune_owner_pivot_b')
            ->and(DB::table('dune_owner_pivot_a')->count())->toBe(1)
            ->and(DB::table('dune_owner_pivot_b')->count())->toBe(1);
        $parent->links()->detach($related->getKey());
        expect(DB::table('dune_owner_pivot_a')->count())->toBe(1)
            ->and(DB::table('dune_owner_pivot_b')->count())->toBe(0);
    } finally {
        config(['dune.owner_probe_pivot' => null]);
        Schema::dropIfExists('dune_owner_pivot_b');
        Schema::dropIfExists('dune_owner_pivot_a');
        Schema::dropIfExists('dune_owner_probe_a');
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
vendor/bin/dune scaffold:feature app Greeting
test ! -f app/Features/Greeting/FeatureServiceProvider.php
vendor/bin/dune scaffold:feature app Greeting --apply
vendor/bin/dune scaffold:feature app Greeting --apply
printf '%s\n' '{"schema":1,"name":"Greeting","owns":["table:greetings","table:greeting_references"],"exports":["FeatureServiceProvider.php"]}' > app/Features/Greeting/feature.json
mkdir -p app/Providers
cat > app/Providers/AppServiceProvider.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Providers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $isProduction = $this->app->isProduction();
        Model::shouldBeStrict(! $isProduction);
        DB::prohibitDestructiveCommands($isProduction);
        Date::use(CarbonImmutable::class);
    }
}
PHP
printf '%s\n' '<?php declare(strict_types=1); return [App\Providers\AppServiceProvider::class, App\Features\Greeting\FeatureServiceProvider::class];' > bootstrap/providers.php
mkdir -p app/Features/Greeting/Services
cat > app/Features/Greeting/Services/Welcome.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Services;
final readonly class Welcome
{
    public function message(): string
    {
        return 'Hello Dune';
    }
}
PHP
cat > app/Features/Greeting/FeatureServiceProvider.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting;
use App\Features\Greeting\Services\Welcome;
use Illuminate\Support\ServiceProvider;
final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Welcome::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Routes/web.php');
        if ($this->app->runningInConsole()) {
            require __DIR__.'/Routes/console.php';
        }
    }
}
PHP
cat > tests/NativeProviderTest.php <<'PHP'
<?php
declare(strict_types=1);
use App\Features\Greeting\Services\Welcome;
uses(Tests\TestCase::class);
it('resolves a native Laravel provider binding', function (): void {
    expect($this->app->make(Welcome::class)->message())->toBe('Hello Dune');
});
PHP
composer dump-autoload
vendor/bin/dune install
sha256sum AGENTS.md .agents/skills/dune-development/SKILL.md .agents/skills/dune-development/references/*.md > native-context-before.txt
vendor/bin/dune install
vendor/bin/dune sync
vendor/bin/dune doctor
sha256sum -c native-context-before.txt
test ! -e .github/workflows/dune.yml
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
php -r '$db = new PDO("pgsql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); $version = (int) $db->query("SHOW server_version_num")->fetchColumn(); if (intdiv($version, 10000) !== 19) { exit(1); }'
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune verify:map
composer ci
vendor/bin/dune diagnose --json > baseline-diagnostics.json
cat baseline-diagnostics.json
php -r '
$report = json_decode(file_get_contents("baseline-diagnostics.json"), true, 512, JSON_THROW_ON_ERROR);
if (!in_array($report["status"], ["clean", "unknown"], true) || $report["violations"] !== 0 || $report["blockers"] !== [] || !in_array("phpstan", $report["checks"], true) || !in_array("doctor", $report["checks"], true)) { exit(1); }
$expected = [
    "app/Features/Greeting/Actions/AttachGreetingReference.php" => 1,
    "app/Features/Greeting/Actions/DeleteGreeting.php" => 2,
    "app/Features/Greeting/Actions/RenameGreeting.php" => 1,
    "app/Features/Greeting/Actions/RecordGreeting.php" => 1,
    "app/Features/Greeting/Models/GreetingReference.php" => 2,
];
foreach ($report["findings"] as $finding) {
    if ($finding["classification"] !== "unknown" || $finding["rule"] !== "architecture.writeOwner.unknown" || ($expected[$finding["file"]] ?? 0) < 1) { exit(1); }
    $expected[$finding["file"]]--;
    $resources = match ($finding["file"]) {
        "app/Features/Greeting/Actions/DeleteGreeting.php" => ["table:greetings", "table:greeting_references"],
        "app/Features/Greeting/Actions/RecordGreeting.php" => ["table:greetings"],
        default => [],
    };
    if ($resources !== [] && (!in_array($finding["resources"][0]["resource"] ?? null, $resources, true) || ($finding["resources"][0]["relationship"] ?? null) !== "same_feature")) { exit(1); }
}
if (array_sum($expected) !== 0) { exit(1); }
'
mkdir -p verify/evidence/greeting
cat > verify/harness.json <<'JSON'
{"schema":1,"journeys":{"greeting":{"launch":["php","artisan","migrate","--force"],"doctor":["php","artisan","route:list","--path=greeting"],"drive":["vendor/bin/pest","tests/GreetingTest.php","tests/GreetingPersistenceTest.php","--log-junit","verify/evidence/greeting/tests.xml"],"evidence":["php","-r","exit(is_file(\"verify/evidence/greeting/tests.xml\") ? 0 : 1);"],"cleanup":["php","artisan","config:clear"],"artifacts":["verify/evidence/greeting/tests.xml"]}}}
JSON
vendor/bin/dune verify:run greeting --dry-run
test ! -f verify/evidence/greeting/tests.xml
vendor/bin/dune verify:run greeting
test -s verify/evidence/greeting/tests.xml

mkdir -p app/Features/Greeting/Queries app/Features/Shipping/Actions app/Platform
printf '%s\n' '{"schema":1,"name":"Shipping","owns":[]}' > app/Features/Shipping/feature.json
cat > app/Features/Greeting/Queries/LocalWrite.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Queries;
use Illuminate\Support\Facades\DB;
final readonly class LocalWrite
{
    public function handle(): void
    {
        DB::table('greetings')->delete();
    }
}
PHP
cat > app/Features/Shipping/Actions/ForeignWrite.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Shipping\Actions;
use Illuminate\Support\Facades\DB;
final readonly class ForeignWrite
{
    public function handle(): void
    {
        DB::table('greetings')->delete();
    }
}
PHP
cat > app/Platform/OutsideWrite.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Platform;
use Illuminate\Database\ConnectionInterface;
final readonly class OutsideWrite
{
    public function handle(ConnectionInterface $db): void
    {
        $db->table('greetings')->delete();
    }
}
PHP
if vendor/bin/dune analyse > unauthorized-write.log 2>&1; then
    echo "Dune accepted a confirmed foreign PostgreSQL write" >&2
    exit 1
fi
grep -F '[architecture.writeOwner]' unauthorized-write.log
grep -F '[architecture.writeOwner.unknown]' unauthorized-write.log
diagnostic_exit=0
vendor/bin/dune diagnose --json > ownership-diagnostics.json || diagnostic_exit=$?
test "$diagnostic_exit" = 1
php -r '
$report = json_decode(file_get_contents("ownership-diagnostics.json"), true, 512, JSON_THROW_ON_ERROR);
$baseline = json_decode(file_get_contents("baseline-diagnostics.json"), true, 512, JSON_THROW_ON_ERROR);
$previous = $baseline["findings"];
if ($report["status"] !== "violations" || $report["violations"] !== 1 || $report["unknowns"] !== $baseline["unknowns"] + 1 || $report["blockers"] !== [] || !in_array("phpstan", $report["checks"], true)) {
    exit(1);
}
$expected = [
    "app/Features/Shipping/Actions/ForeignWrite.php" => ["App\\Features\\Shipping", "foreign_feature", "violation", "delegate_via_public_api"],
    "app/Platform/OutsideWrite.php" => [null, "outside_feature", "unknown", "ownership_proof_required"],
];
foreach ($report["findings"] as $finding) {
    if (($index = array_search($finding, $previous, true)) !== false) {
        unset($previous[$index]);
        continue;
    }
    if (!isset($expected[$finding["file"]])) {
        exit(1);
    }
    [$feature, $relationship, $classification, $resolution] = $expected[$finding["file"]];
    if ($finding["feature"] !== $feature || $finding["classification"] !== $classification || $finding["resolution"] !== $resolution || $finding["resources"][0]["relationship"] !== $relationship || $finding["resources"][0]["resource"] !== "table:greetings" || $finding["resources"][0]["owner"]["feature_id"] !== "app/Features/Greeting") {
        exit(1);
    }
    unset($expected[$finding["file"]]);
}
exit($expected === [] && $previous === [] ? 0 : 1);
'
rm -r app/Features/Shipping
vendor/bin/dune analyse > unknown-write.log
grep -F 'app/Platform/OutsideWrite.php:' unknown-write.log | grep -F '[architecture.writeOwner.unknown]'
vendor/bin/dune diagnose --json > unknown-diagnostics.json
php -r '$report = json_decode(file_get_contents("unknown-diagnostics.json"), true, 512, JSON_THROW_ON_ERROR);  $baseline = json_decode(file_get_contents("baseline-diagnostics.json"), true, 512, JSON_THROW_ON_ERROR); $expected = $baseline["findings"]; $added = 0; foreach ($report["findings"] as $finding) { if (($index = array_search($finding, $expected, true)) !== false) { unset($expected[$index]); } elseif ($finding["file"] === "app/Platform/OutsideWrite.php" && $finding["classification"] === "unknown") { $added++; } else { exit(1); } } exit($report["status"] === "unknown" && $report["violations"] === 0 && $report["blockers"] === [] && $report["unknowns"] === $baseline["unknowns"] + 1 && $added === 1 && $expected === [] ? 0 : 1);'
rm app/Features/Greeting/Queries/LocalWrite.php app/Platform/OutsideWrite.php

cat > bootstrap/bad.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
DB::table('greetings')->delete();
PHP
vendor/bin/dune analyse > bootstrap-write.log 2>&1
grep -F 'bootstrap/bad.php:' bootstrap-write.log | grep -F '[architecture.writeOwner.unknown]'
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

sha256sum app/Features/Greeting/feature.json app/Features/Greeting/FeatureServiceProvider.php bootstrap/providers.php > feature-before-sync.txt
vendor/bin/dune sync
sha256sum -c feature-before-sync.txt
vendor/bin/dune check

vendor/bin/dune routes:snapshot > before.json
vendor/bin/dune cache:check > cache-comparison.json
grep -F '"same": true' cache-comparison.json
vendor/bin/dune routes:snapshot > after.json
vendor/bin/dune routes:compare before.json after.json
test ! -e bootstrap/cache/platform.php
mv app/Features/Greeting/feature.json app/Features/Greeting/feature.json.hidden
php artisan greeting:say | grep -F 'Hello Console'
php artisan schedule:list | grep -F 'greeting:say'
php artisan optimize
test ! -e bootstrap/cache/platform.php
php artisan greeting:say | grep -F 'Hello Console'
php artisan schedule:list | grep -F 'greeting:say'
php -d auto_prepend_file=vendor/aiarmada/dune/bin/route-snapshot.php artisan route:list --json -vv > optimized.json
vendor/bin/dune routes:compare before.json optimized.json
php artisan optimize:clear
mv app/Features/Greeting/feature.json.hidden app/Features/Greeting/feature.json

cp routes/web.php routes/web.php.original
printf '\n\\Illuminate\\Support\\Facades\\Route::get("/vendor-handler", \\Illuminate\\Routing\\RedirectController::class)->withoutMiddleware("web");\n' >> routes/web.php
vendor/bin/dune cache:check > vendor-handler.json
grep -F '"same": true' vendor-handler.json
mv routes/web.php.original routes/web.php

cat > app/Features/Greeting/Actions/Bad.php <<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Greeting\Actions;
final readonly class WrongName {}
PHP
if vendor/bin/dune architecture > violation.log 2>&1; then
    echo "Dune accepted a deliberate consumer architecture violation" >&2
    exit 1
fi
grep -F '[namespace-path]' violation.log
rm app/Features/Greeting/Actions/Bad.php
printf '\n# unauthorized change\n' >> .dune/phpstan.neon
if vendor/bin/dune doctor > drift.log 2>&1; then
    echo "Dune accepted modified mandatory analysis configuration" >&2
    exit 1
fi
grep -F '.dune/phpstan.neon' drift.log
diagnostic_exit=0
vendor/bin/dune diagnose --json > drift-diagnostics.json || diagnostic_exit=$?
test "$diagnostic_exit" = 2
php -r '$report = json_decode(file_get_contents("drift-diagnostics.json"), true, 512, JSON_THROW_ON_ERROR); if ($report["status"] !== "blocked" || !in_array("doctor", array_column($report["blockers"], "check"), true) || in_array("phpstan", $report["checks"], true)) { exit(1); }'

rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
APP_ENV=production composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --classmap-authoritative
php -r 'require "vendor/autoload.php"; if (class_exists("AIArmada\\Dune\\Runner") || Composer\InstalledVersions::isInstalled("aiarmada/dune") || Composer\InstalledVersions::isInstalled("laravel/boost")) { exit(1); }'
test ! -e vendor/aiarmada/dune
test ! -e vendor/laravel/boost
php -r '$packages = require "bootstrap/cache/packages.php"; if (isset($packages["aiarmada/dune"]) || isset($packages["laravel/boost"])) { exit(1); }'
php artisan route:list --json | grep -F 'greeting'
mv app/Features/Greeting/feature.json app/Features/Greeting/feature.json.hidden
php artisan config:cache
php artisan route:cache
php artisan route:list --json | grep -F 'greeting'
php artisan optimize:clear
mv app/Features/Greeting/feature.json.hidden app/Features/Greeting/feature.json

cat > database/migrations/2026_01_02_000000_create_production_probe_table.php <<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dune_production_probe', static function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dune_production_probe');
    }
};
PHP
APP_ENV=production php artisan config:cache
APP_ENV=production php artisan migrate --force
APP_ENV=production php artisan migrate:status | grep -F 'create_production_probe_table'
APP_ENV=production php artisan route:cache
APP_ENV=production php artisan route:list --json | grep -F 'greeting'
if APP_ENV=production php artisan migrate:rollback --step=1 --force > production-rollback.log 2>&1; then
    echo 'Production rollback unexpectedly bypassed the destructive-command guard' >&2
    exit 1
fi
grep -F 'This command is prohibited from running in this environment' production-rollback.log
APP_ENV=production php artisan optimize:clear
APP_ENV=testing php artisan migrate:rollback --step=1 --force
APP_ENV=testing php artisan migrate:status | grep -E 'create_production_probe_table.*Pending'
APP_ENV=testing php artisan optimize:clear
