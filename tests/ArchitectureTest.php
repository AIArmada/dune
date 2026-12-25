<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;
use AIArmada\Dune\CatalogSet;
use AIArmada\Dune\Diagnostics;
use AIArmada\Dune\Drivers\ProcessRunner;
use AIArmada\Dune\Installer;
use AIArmada\Dune\JsonDocument;
use AIArmada\Dune\OwnershipCacheMeta;
use AIArmada\Dune\OwnershipRule;
use AIArmada\Dune\ProcessFailure;
use AIArmada\Dune\Project;
use AIArmada\Dune\Scaffolder;
use AIArmada\Dune\VerificationMap;
use AIArmada\Dune\WorkspaceContexts;
use Symfony\Component\Process\Process;

function duneOwnershipConfig(Project $project): string
{
    $coordinates = $project->memberCoordinates($project->memberDirectories());
    $contexts = new WorkspaceContexts($project, $project->sources(), $coordinates);
    $path = $project->root.'/.dune/ownership-test.neon';
    $profile = new Installer($project)->analysisProfile('.', $contexts->observed['.'], true);
    if (! is_dir($project->root.'/.dune/cache')) {
        mkdir($project->root.'/.dune/cache', 0700);
    }
    file_put_contents($path, str_replace("    level: 8\n    ignoreErrors:\n        -\n            identifier: 'missingType.generics'\n            reportUnmatched: false\n", '', $profile));

    return $path;
}

function duneApp(array $extra = []): array
{
    return array_replace([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"test":["pest --parallel"]}}',
        'artisan' => '<?php declare(strict_types=1);',
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue {}',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public string $id) {} }',
    ], $extra);
}

it('looks up a declared resource deterministically using the canonical project catalog', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices","store:billing"]}',
        'app/Features/Billing/Actions/Second.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; final readonly class Second {}',
    ]), function (Project $project): void {
        $command = [PHP_BINARY, dirname(__DIR__).'/bin/dune', 'inventory'];
        $all = new Process($command, $project->root);
        $all->mustRun();
        $inventory = json_decode($all->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($inventory[0]['owners']['table:invoices'])->toBe('Billing')
            ->and($inventory[0]['member'])->toBe('.')
            ->and($inventory[0]['package'])->toBe('example/app');
        $lookup = new Process([...$command, 'table:invoices'], $project->root);
        $lookup->mustRun();
        expect(json_decode($lookup->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([
            'resource' => 'table:invoices',
            'path' => 'app',
            'feature' => 'App\Features\Billing',
            'feature_id' => 'app/Features/Billing',
            'member' => '.',
            'package' => 'example/app',
            'manifest' => 'app/Features/Billing/feature.json',
        ]);
        $store = new Process([...$command, 'store:billing'], $project->root);
        $store->mustRun();
        expect(json_decode($store->getOutput(), true, 512, JSON_THROW_ON_ERROR)['feature_id'])->toBe('app/Features/Billing');
        $manifestPath = $project->root.'/app/Features/Billing/feature.json';
        $manifest = $project->manifest('app/Features/Billing/feature.json');
        $manifest['owns'] = array_reverse($manifest['owns']);
        file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        $reordered = new Process($command, $project->root);
        $reordered->mustRun();
        expect($reordered->getOutput())->toBe($all->getOutput());
        $reorderedLookup = new Process([...$command, 'table:invoices'], $project->root);
        $reorderedLookup->mustRun();
        expect($reorderedLookup->getOutput())->toBe($lookup->getOutput());
        $unknown = new Process([...$command, 'table:unknown'], $project->root);
        $unknown->run();
        expect($unknown->getExitCode())->toBe(2)
            ->and($unknown->getOutput())->toBe('')
            ->and($unknown->getErrorOutput())->toContain('No declared owner for resource: table:unknown');
    });
});

it('rejects private cross-feature dependencies despite native model and helper choices', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "other"; }',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; use Illuminate\\Http\\Request; class InvoiceId { public Request $request; }',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Actions; use App\\Features\\Billing\\Models\\Invoice; final readonly class Ship { public function run(Invoice $invoice): void { sleep(1); } }',
    ]), function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[feature-private]');
    });
});

it('rejects duplicate ownership', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":["table:invoices"]}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Actions; final readonly class Ship {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'duplicate resource');
    });
});

it('installs idempotently while preserving test commands and detecting drift', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $first = file_get_contents($project->root.'/composer.json');
        $installer->install();
        expect(file_get_contents($project->root.'/composer.json'))->toBe($first)
            ->and($project->manifest()['scripts']['test'])->toBe(['pest --parallel'])
            ->and($installer->drift())->toBe([]);
        file_put_contents($project->root.'/.dune/phpstan.neon', "parameters:\n    level: 0\n");
        expect(implode("\n", $installer->drift()))->toContain('.dune/phpstan.neon');
    });
});

it('rejects proven package dependencies on an actual host regardless of its namespace', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","extra":{"dune":{"workspace":{"members":["apps/host"]}}}}',
        'apps/host/composer.json' => '{"name":"example/host","autoload":{"psr-4":{"Example\\\\Host\\\\":"app/"}}}',
        'apps/host/artisan' => '<?php declare(strict_types=1);',
        'apps/host/app/User.php' => '<?php namespace Example\\Host; class User {}',
        'packages/library/composer.json' => '{"name":"example/library","autoload":{"psr-4":{"App\\\\":"src/"}}}',
        'packages/library/src/Thing.php' => '<?php namespace App; use Example\\Host\\User; class Thing { public function run(User $user): void {} }',
        'packages/library/src/Other.php' => '<?php namespace App; class Other { public function run(Thing $thing): void {} }',
    ], function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('Thing.php:1 [package-host]')
            ->and($errors)->not->toContain('Other.php');
        $applications = array_column($project->sources(), 'application', 'namespace');
        expect($applications['App'])->toBeFalse()
            ->and($applications['Example\\Host'])->toBeTrue();
    });
});

it('rejects private dependencies, suppressions and namespace violations', function (): void {
    duneFixture(duneApp([
        'app/Platform/Registry.php' => '<?php declare(strict_types=1); namespace App\\Platform; use App\\Features\\Billing\\Actions\\Issue; final class Registry {}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider { public function boot(): void {} }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; class Issue { public function run(): void { /* narration */ env("X"); resolve("Y"); /* @phpstan-ignore-next-line */ } }',
        'app/Features/Billing/Actions/Wrong.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Other {}',
    ]), function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[feature-private]', '[no-suppression]', '[namespace-path]');
    });
});

it('preserves arbitrary consumer Composer scripts and JSON byte for byte', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"require-dev":{},"extra":{"empty":{},"list":[{},[]]},"scripts":{"test":["@test:pest","@integration","@arch:check"],"test:pest":"pest --parallel","integration":"php verify.php","arch:check":"phpstan analyse -c tools/architecture.neon","filtered":"pest --exclude-group=slow"}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $original = file_get_contents($project->root.'/composer.json');
        $installer->install();
        expect(file_get_contents($project->root.'/composer.json'))->toBe($original)
            ->and($installer->drift())->toBe([]);
        $manifest = $project->manifest();
        $manifest['scripts']['test'] = ['php custom-test.php'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($installer->drift())->toBe([]);
        $updated = file_get_contents($project->root.'/composer.json');
        $installer->install();
        expect(file_get_contents($project->root.'/composer.json'))->toBe($updated);
    });
});

it('distinguishes direct builder ownership from dynamic and retargeted writes in one analysis', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php

namespace App\Features\Billing\Actions;

use Illuminate\Database\Query\Builder;

class Issue
{
    public function run(Builder $query, string $table): void
    {
        \Illuminate\Support\Facades\DB::table('invoices')->insert(['id' => 1]);
        $query->from($table)->insert(['id' => 1]);
        $query->from('invoices')->from($table)->insert(['id' => 1]);
        $query->from('invoices')->fromRaw('other')->delete();
    }
}
PHP,
        'app/Features/Billing/Queries/Record.php' => '<?php namespace App\Features\Billing\Queries; use Illuminate\Database\Query\Builder; class Record { public function run(Builder $query): void { \\Illuminate\\Support\\Facades\\DB::table("invoices")->insert(["id" => 1]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $file = $project->root.'/app/Features/Billing/Actions/Issue.php';
        expect($report['errors'])->toBe([])
            ->and(array_keys($report['files']))->toBe([$file])
            ->and(array_column($report['files'][$file]['messages'], 'line'))->toBe([12, 13, 14])
            ->and(array_column($report['files'][$file]['messages'], 'identifier'))->toBe(array_fill(0, 3, 'architecture.writeOwner.unknown'));
    });
});

it('rejects removed extension metadata and test suppression shortcuts', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[],"extensions":{"tools":["App\\\\Features\\\\Billing\\\\Extensions\\\\Tool","App\\\\Features\\\\Billing\\\\Extensions\\\\Tool"]}}',
        'app/Features/Billing/Extensions/Tool.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Extensions; final class Tool {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid feature manifest');
    });

    duneFixture(duneApp(['tests/BadTest.php' => '<?php declare(strict_types=1); todo("missing"); it("skipped")->skipIf(true);']), function (Project $project): void {
        expect(new Architecture($project)->check())->toHaveCount(2);
    });
});

it('accepts grouped and ungrouped native feature routes', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/web.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["web"])->group(function (): void { Route::prefix("billing")->name("billing.")->group(function (): void { Route::get("/", fn () => "ok"); }); });',
        'app/Features/Billing/Routes/api.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::group(["middleware" => "api", "prefix" => "billing", "as" => "billing."], function (): void { Route::get("/", fn () => "ok"); });',
        'app/Features/Billing/Routes/named.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::group(routes: function (): void { Route::get("/", fn () => "ok"); }, attributes: ["middleware" => "api", "prefix" => "billing", "as" => "billing."]);',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Routes/web.php', '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::get("/", fn () => "ok");');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('excludes generated Laravel cache files from architecture scanning without managing consumer quality configuration', function (): void {
    duneFixture(duneApp(['bootstrap/cache/services.php' => '<?php return array();']), function (Project $project): void {
        $files = new Installer($project)->managedFiles();
        expect(array_keys($files))->toBe(['.dune/phpstan.neon']);
        expect($project->phpFiles('bootstrap'))->toBe([]);
    });
});

it('requires a single workspace root development installation and prohibits runtime imports', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"aiarmada/dune":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use AIArmada\\Dune\\Architecture; final readonly class Issue { public function run(Architecture $architecture): void {} }',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'require-dev')
            ->and(implode("\n", new Architecture($project)->check()))->toContain('[development-only]', 'Consumer runtime code');
    });

    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require-dev":{"aiarmada/dune":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","require-dev":{"aiarmada/dune":"*"},"autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Entry.php' => '<?php namespace Example\Ledger; class Entry {}',
    ]), function (Project $project): void {
        expect($project->developmentDependencyErrors())->toBe(['packages/ledger/composer.json [development-only] Install aiarmada/dune once in workspace root require-dev.']);
        file_put_contents($project->root.'/packages/ledger/composer.json', '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}');
        expect($project->developmentDependencyErrors())->toBe([]);
    });
});

it('checks literal class references, fully qualified PHPDoc types and injected SDK clients', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Actions; use Illuminate\\Http\\Client\\Factory; final readonly class Ship { public function run(Factory $http): bool { return class_exists("App\\\\Features\\\\Billing\\\\Models\\\\Invoice"); } }',
        'app/Features/Shipping/Api/Result.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Api; final readonly class Result { /** @param list<\\App\\Features\\Billing\\Models\\Invoice> $items */ public function __construct(public array $items) {} }',
        'app/Features/Shipping/Api/Response.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Api; final readonly class Response { public function __construct(public \\Psr\\Http\\Message\\ResponseInterface $response) {} }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'Ship.php:1 [feature-private]',
            'Result.php:1 [feature-private]',
        );
    });
});

it('refuses symlinked source entries and managed configuration before modifying the manifest', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $file = $project->root.'/app/Features/Billing/Actions/Issue.php';
        symlink($file, $project->root.'/app/Features/Billing/Actions/Alias.php');
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Symlinked source entry');
        unlink($project->root.'/app/Features/Billing/Actions/Alias.php');
        mkdir($project->root.'/.dune');
        $original = file_get_contents($project->root.'/composer.json');
        symlink($file, $project->root.'/.dune/phpstan.neon');
        expect(fn () => new Installer($project)->install())->toThrow(RuntimeException::class, 'symlinked managed file')
            ->and(file_get_contents($project->root.'/composer.json'))->toBe($original);
    });
});

it('rejects private feature imports across monorepo packages while allowing their public API', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"example/billing":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'packages/billing/composer.json' => '{"name":"example/billing","autoload":{"psr-4":{"Example\\\\Billing\\\\":"src/"}}}',
        'packages/billing/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":[]}',
        'packages/billing/src/Features/Ledger/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'packages/billing/src/Features/Ledger/Api/Balance.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger\\Api; class Balance { public function __construct(public \\Illuminate\\Support\\Collection $entries) {} }',
        'packages/billing/src/Features/Ledger/Actions/Adjust.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger\\Actions; class Adjust {}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Example\\Billing\\Features\\Ledger\\Api\\Balance; class Issue { public function run(Balance $balance): void {} }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Example\\Billing\\Features\\Ledger\\Actions\\Adjust; final readonly class Issue { public function run(Adjust $adjust): void {} }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[feature-private]', 'Cross-package feature access');
    });
});

it('distinguishes known foreign package writes from unassociated root configuration', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Write { public function run(Builder $query): void { \\Illuminate\\Support\\Facades\\DB::table("invoices")->insert(["id" => 1]); } }',
        'config/bad.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Query\\Builder; return static function (Builder $query): void { $query->from("invoices")->delete(); };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'packages/ledger/src/Actions/Write.php', 'config/bad.php'], $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'belongs to', 'Manifest: app/Features/Billing/feature.json', 'architecture.writeOwner.unknown', 'config/bad.php');
    });
});

it('directs a same-root foreign writer to the existing owning feature and its public API', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
        'app/Features/Shipping/Actions/Record.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping\Actions; use Illuminate\Support\Facades\DB; final readonly class Record { public function run(): void { DB::table("invoices")->insert(["id" => 1]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Shipping/Actions/Record.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $file = array_first($report['files']);
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($file['messages'], 'identifier'))->toBe(['architecture.writeOwner'])
            ->and($file['messages'][0]['message'])->toContain('Caller: App\\Features\\Shipping\\Actions\\Record', 'owner App\\Features\\Billing', 'Manifest: app/Features/Billing/feature.json', 'Delegate confirmed foreign writes through the owning public API.');
    });
});

it('accepts quiet native writes in any owning feature class and abstract model declarations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; final readonly class Issue { public function run(): void { (new Invoice)->saveQuietly(); (new Invoice)->deleteQuietly(); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Queries; use App\Features\Billing\Models\Invoice; final readonly class Bad { public function run(Invoice $invoice): void { $invoice->saveQuietly(); $invoice->deleteQuietly(); } }',
        'app/Features/Billing/Persistence/GuardedInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Persistence; abstract class GuardedInvoice extends \Illuminate\Database\Eloquent\Model { public function save(array $options = []): bool { return parent::save($options); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php', 'app/Features/Billing/Models/Invoice.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $bad = $report['files'][$project->root.'/app/Features/Billing/Queries/Bad.php']['messages'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($bad, 'identifier'))->toBe(['architecture.writeOwner.unknown', 'architecture.writeOwner.unknown'])
            ->and(array_column(array_column($bad, 'metadata'), 'reason'))->toBe(['unconfirmed_target', 'unconfirmed_target'])
            ->and($report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [])->toBe([], $process->getOutput())
            ->and(new Architecture($project)->check())->toBe([]);
    });
});

it('accepts native model lifecycle methods in the owning feature', function (): void {
    $model = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Model;
final class Invoice extends Model
{
    protected $table = 'invoices';
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }
    public function delete(): ?bool
    {
        return parent::delete();
    }
    protected function performDeleteOnModel(): void
    {
        parent::performDeleteOnModel();
    }
}
PHP;
    $action = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
final readonly class Issue
{
    public function run(Invoice $invoice): void
    {
        $invoice->saveQuietly();
        $invoice->deleteQuietly();
    }
}
PHP;
    $manifest = json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => ['table:invoices']], JSON_THROW_ON_ERROR);
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => $manifest,
        'app/Features/Billing/Models/Invoice.php' => $model,
        'app/Features/Billing/Actions/Issue.php' => $action,
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Models/Invoice.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 5, 'architecture.writeOwner.unknown'));
    });
});

it('keeps native model implementation independent of logical resource declarations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices","store:billing"]}',
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { use \Illuminate\Database\Eloquent\Factories\HasFactory; protected $guarded = []; public function getTable(): string { return (string) config("billing.table", "invoices"); } }',
        'app/Features/Billing/Models/Reference.php' => '<?php namespace App\Features\Billing\Models; class Reference extends \Illuminate\Database\Eloquent\Model {}',
        'app/Features/Billing/Config/billing.php' => '<?php return ["table" => env("BILLING_TABLE", "invoices")];',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/feature.json' => '{"schema":1,"name":"Ledger","owns":["table:entries"]}',
        'packages/ledger/src/Models/Entry.php' => '<?php namespace Example\Ledger\Models; class Entry extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return (string) config("ledger.table", "entries"); } }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([])
            ->and(new CatalogSet($project)->resource('table:invoices')['feature_id'])->toBe('app/Features/Billing')
            ->and(new CatalogSet($project)->resource('table:entries')['feature_id'])->toBe('packages/ledger/src');
    });
});

it('requires explicit public exports for native feature provider composition', function (): void {
    duneFixture(duneApp([
        'bootstrap/providers.php' => '<?php declare(strict_types=1); return [\\App\\Features\\Billing\\FeatureServiceProvider::class];',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":[]}',
        'packages/ledger/src/Features/Ledger/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Features\\Ledger; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'packages/ledger/src/LedgerServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; use Example\\Ledger\\Features\\Ledger\\FeatureServiceProvider; final class LedgerServiceProvider extends \\Illuminate\\Support\\ServiceProvider { public function register(): void { $this->app->register(FeatureServiceProvider::class); } }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('bootstrap/providers.php:1 [feature-private]', 'LedgerServiceProvider.php:1 [feature-private]');
        foreach (['app/Features/Billing', 'packages/ledger/src/Features/Ledger'] as $directory) {
            $path = $directory.'/feature.json';
            $manifest = $project->manifest($path);
            $manifest['exports'] = ['FeatureServiceProvider.php'];
            file_put_contents($project->root.'/'.$path, json_encode($manifest, JSON_THROW_ON_ERROR));
        }
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('detects transitive production Dune installation and runtime references in root configuration', function (): void {
    duneFixture(duneApp([
        'composer.lock' => '{"packages":[{"name":"aiarmada/dune"}],"packages-dev":[]}',
        'config/dune.php' => '<?php declare(strict_types=1); return \\AIArmada\\Dune\\Architecture::class;',
    ]), function (Project $project): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain('composer.lock [development-only]', 'config/dune.php:1 [development-only]');
    });

    duneFixture(duneApp(['composer.lock' => '{"packages":[],"packages-dev":[{"name":"aiarmada/dune"}]}']), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('rejects PSR-4 source mappings into excluded directories', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","Hidden\\\\":"app/vendor/"}}}',
        'app/vendor/Hidden.php' => '<?php declare(strict_types=1); namespace Hidden; final class Hidden {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Excluded or noncanonical PSR-4 source path');
    });
});

it('requires production autoload files and classmaps to be covered by scanned source roots', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"},"files":["app/Support/helpers.php"],"classmap":["app/Support/"]}}',
        'app/Support/helpers.php' => '<?php declare(strict_types=1); function example_helper(): int { return 1; }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        $manifest = $project->manifest();
        $manifest['autoload']['files'][] = 'hidden.php';
        file_put_contents($project->root.'/hidden.php', '<?php declare(strict_types=1);');
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'inside a scanned PSR-4 source root');
    });
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"},"classmap":["hidden/"]}}',
        'hidden/Old.php' => '<?php class Old {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Production autoload classmap');
    });
});

it('permits native transaction placement while enforcing migration-only schema mutations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\ConnectionInterface; final readonly class Issue { public function run(ConnectionInterface $db): void { $db->transaction(static fn (): int => 1); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Schema\\PostgresBuilder; final readonly class Bad { public function run(ConnectionInterface $db, PostgresBuilder $schema): void { $db->transaction(static fn (): int => 1); $schema->drop("invoices"); $schema->dropAllTypes(); $schema->createDatabase("unowned"); $schema->dropDatabaseIfExists("unowned"); } }',
        'database/seeders/BadSeeder.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Schema\\Builder; function seed_schema(Builder $schema): void { $schema->drop("invoices"); }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php', 'database/seeders/BadSeeder.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['totals']['file_errors'])->toBe(5)
            ->and($process->getOutput())->toContain('architecture.schemaMutation', 'database/seeders/BadSeeder.php');
    });
});

it('resolves constant dynamic mutation calls and explicit constant targets without allowing unknown retargeting', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { private const string TABLE = "invoices"; public function run(Builder $query): void { $method = "insert"; \\Illuminate\\Support\\Facades\\DB::table(self::TABLE)->{$method}(["id" => 1]); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; final readonly class Bad { public function run(Builder $query, string $table): void { $method = "delete"; $query->from($table)->{$method}(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'Bad.php')
            ->and($process->getOutput())->not->toContain('Issue.php');
    });
});

it('accepts native public contracts, extensible actions and dependency injection', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\DateTimeImmutable $date, public \\Carbon\\CarbonImmutable $carbon) {} }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Api/InvoiceId.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\DateTimeInterface $date, public \\Carbon\\Carbon $carbon, public \\ArrayObject $metadata) {} }');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; class Issue { public function __construct(private \\Illuminate\\Http\\Request $request, private \\Psr\\Container\\ContainerInterface $container) {} }');
        file_put_contents($project->root.'/app/Features/Billing/Api/NativeInvoice.php', '<?php declare(strict_types=1); namespace App\Features\Billing\Api; use App\Features\Billing\Models\Invoice; class NativeInvoice { public function __construct(public Invoice $invoice, public \\Illuminate\\Support\\Collection $items) {} }');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Resolve.php', '<?php namespace App\Features\Billing\Actions; class Resolve { public function __construct(private \Illuminate\Contracts\Container\Container $container) {} public function run(): object { return $this->container->make(\stdClass::class); } }');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('reports direct PDO execution without interpreting opaque dispatch or reads', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; use Illuminate\\Contracts\\Cache\\Repository; use PDO; final readonly class Bad { public function run(Builder $query, Repository $cache, PDO $pdo, string $method): void { $query->from("invoices")->{$method}(); $cache->{$method}(); $pdo->exec("DELETE FROM invoices"); } }',
        'app/Features/Billing/Queries/Read.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; use Illuminate\\Contracts\\Cache\\Repository; final readonly class Read { public function run(Builder $query, Repository $cache): void { $query->from("invoices")->get(); $cache->get("key"); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Queries/Bad.php', 'app/Features/Billing/Queries/Read.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'unresolved resource')
            ->and($process->getOutput())->not->toContain('Read.php');
    });
});

it('rejects duplicate JSON keys including escaped equivalents without confusing nested objects', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[],"\\u006fwns":[]}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Duplicate JSON key owns');
    });
    duneFixture(duneApp([
        'composer.lock' => '{"packages":[{"name":"first","extra":{"name":"nested"}},{"name":"second"}],"packages-dev":[]}',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/composer.json', '{"name":"example/app","autoload":{},"autoload":{"psr-4":{"App\\\\":"app/"}}}');
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Duplicate JSON key autoload');
    });
});

it('previews installer changes without writing and preserves custom CI steps', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"ci":["@custom"],"custom":"php verify.php"}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $original = file_get_contents($project->root.'/composer.json');
        expect($installer->changes())->toMatchArray(['.dune/phpstan.neon' => 'create'])
            ->and(file_get_contents($project->root.'/composer.json'))->toBe($original)
            ->and(is_dir($project->root.'/.dune'))->toBeFalse();
        $installer->install();
        expect($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([])
            ->and($project->manifest()['scripts']['ci'])->toBe(['@custom']);
        $manifest = $project->manifest();
        $manifest['scripts']['ci'] = ['@custom'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($installer->drift())->toBe([]);
    });
});

it('resolves named table arguments instead of trusting an alias in the first position', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { \\Illuminate\\Support\\Facades\\DB::table("invoices")->from(as: "alias", table: "invoices")->delete(); \\Illuminate\\Support\\Facades\\DB::table("invoices")->from(as: "invoices", table: "foreign")->delete(); \\Illuminate\\Support\\Facades\\DB::table("invoices")->from("invoices", "alias")->delete(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'of table:foreign')
            ->and($process->getOutput())->not->toContain('of table:alias');
    });
});

it('exempts only canonical migration paths from ownership checks', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Database/Migrations/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions\\Database\\Migrations; use Illuminate\\Database\\Schema\\Builder; final readonly class Bad { public function run(Builder $schema): void { $schema->drop("invoices"); } }',
        'app/Features/Billing/Database/Migrations/2026_01_01_000000_create_invoices.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Support\\Facades\\Schema; return new class extends Migration { public function up(): void { Schema::dropIfExists("invoices"); } };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Database/Migrations/Bad.php', 'app/Features/Billing/Database/Migrations/2026_01_01_000000_create_invoices.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.schemaMutation', 'Bad.php')
            ->and($process->getOutput())->not->toContain('create_invoices.php');
    });
});

it('scans package bootstrap without generated cache and rejects private imports in package root files', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":[]}',
        'packages/ledger/src/Features/Ledger/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Features\\Ledger; final class FeatureServiceProvider extends \\Illuminate\\Support\\ServiceProvider {}',
        'packages/ledger/config/ledger.php' => '<?php declare(strict_types=1); return \\Example\\Ledger\\Features\\Ledger\\FeatureServiceProvider::class;',
        'packages/ledger/bootstrap/providers.php' => '<?php declare(strict_types=1); return [\\Example\\Ledger\\Features\\Ledger\\FeatureServiceProvider::class];',
        'packages/ledger/bootstrap/cache/generated.php' => '<?php declare(strict_types=1); return [\\App\\Features\\Billing\\Actions\\Issue::class];',
    ]), function (Project $project): void {
        expect($project->paths())->toContain('packages/ledger/bootstrap')
            ->and($project->phpFiles('packages/ledger/bootstrap'))->toBe(['packages/ledger/bootstrap/providers.php']);
        $managed = new Installer($project)->managedFiles();
        expect(array_keys($managed))->toBe(['.dune/phpstan.neon']);
        $errors = new Architecture($project)->check();
        expect($errors)->toHaveCount(2)
            ->and(implode("\n", $errors))->toContain('config/ledger.php:1 [feature-private]', 'bootstrap/providers.php:1 [feature-private]')
            ->and(implode("\n", $errors))->not->toContain('generated.php');
    });
});

it('recognizes unresolved full SQL execution without prescribing read fragments', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Read.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Query\\Builder; final readonly class Read { public function run(ConnectionInterface $db, Builder $query, int $id): void { (new \Illuminate\Database\Connection(null))->select("select * from invoices where id = ?", [$id]); $query->from("invoices")->whereRaw("id = ?", [$id])->get(); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Query\\Builder; final readonly class Bad { /** @param literal-string $fragment */ public function run(ConnectionInterface $db, Builder $query, string $input, string $fragment): void { $db->select("select * from invoices where id = ".$input); $query->whereRaw($fragment)->get(); $db->select("/* read? */ DELETE FROM invoices RETURNING id"); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Queries/Read.php', 'app/Features/Billing/Queries/Bad.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(2)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'of table:invoices')
            ->and($process->getOutput())->not->toContain('Read.php');
    });
});

it('recognizes direct class-string mutations without diagnosing callable construction', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Read.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; final readonly class Read { public function run(Builder $query): void { ($query->from("invoices")->get(...))(); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; use Illuminate\\Support\\Facades\\DB; final readonly class Bad { public function run(Builder $query): void { ($query->from("invoices")->delete(...))(); $db = DB::class; $db::delete("delete from invoices"); ($db::delete(...))("delete from invoices"); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Queries/Read.php', 'app/Features/Billing/Queries/Bad.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'Unresolved durable mutation')
            ->and($process->getOutput())->not->toContain('Read.php');
    });
});

it('recognizes direct Capsule SQL execution without diagnosing callable construction', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Capsule\\Manager; final readonly class Issue { public function run(): void { Manager::table("invoices")->insert(["id" => 1]); } }',
        'database/migrations/2026_01_01_000000_capsule.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Capsule\\Manager; use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Database\\Schema\\Blueprint; return new class extends Migration { public function up(): void { Manager::connection()->setTablePrefix("other_"); Manager::schema()->create("invoices", static function (Blueprint $table): void { $table->id(); }); } };',
        'database/migrations/2026_01_01_000001_capsule_forward.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Capsule\\Manager; use Illuminate\\Database\\Migrations\\Migration; return new class extends Migration { public function up(): void { Manager::setTablePrefix("other_"); } };',
        'app/Features/Billing/Queries/CapsuleCalls.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use Closure;
use Illuminate\Database\Capsule\Manager;
final readonly class CapsuleCalls {
    public function run(): void {
        Manager::setTablePrefix('other_');
        Manager::statement('DELETE FROM invoices');
        call_user_func([Manager::class, 'setTablePrefix'], 'other_');
        $callback = [Manager::class, 'statement'];
        Closure::fromCallable($callback);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'database/migrations/2026_01_01_000000_capsule.php', 'database/migrations/2026_01_01_000001_capsule_forward.php', 'app/Features/Billing/Queries/CapsuleCalls.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Queries/CapsuleCalls.php']['messages'] ?? [];
        $ownership = array_values(array_filter($messages, static fn (array $message): bool => ($message['identifier'] ?? null) === 'architecture.writeOwner.unknown'));
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['errors'])->toBe([])
            ->and(array_column($ownership, 'line'))->toBe([9])
            ->and($report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [])->toBe([], $process->getOutput())
            ->and($report['files'][$project->root.'/database/migrations/2026_01_01_000000_capsule.php']['messages'] ?? [])->toBe([], $process->getOutput())
            ->and(array_filter($report['files'][$project->root.'/database/migrations/2026_01_01_000001_capsule_forward.php']['messages'] ?? [], static fn (array $message): bool => str_starts_with($message['identifier'] ?? '', 'architecture.')))->toBe([], $process->getOutput());
    });
});

it('rejects overlapping source roots and duplicate namespaces across directories', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","App\\\\Features\\\\Billing\\\\":"app/Features/Billing/"}}}',
    ]), function (Project $project): void {
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Overlapping PSR-4 source roots');
    });
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":["app/","other/"]}}}',
        'other/Other.php' => '<?php declare(strict_types=1); namespace App; final class Other {}',
    ]), function (Project $project): void {
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Ambiguous PSR-4 namespace');
    });
});

it('limits Laravel database mapping exclusions to canonical paths and rejects symlinked manifests', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","Database\\\\Factories\\\\":"database/factories/","Database\\\\Seeders\\\\":"database/seeders/"}}}',
        'database/factories/InvoiceFactory.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project): void {
        expect($project->sources())->toHaveCount(1)
            ->and($project->paths())->toContain('database');
        $manifest = $project->manifest();
        $manifest['autoload']['psr-4']['Database\\Factories\\'] = 'hidden/';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Noncanonical Laravel database namespace');
        mkdir($project->root.'/packages');
        mkdir($project->root.'/packages/hidden');
        symlink($project->root.'/composer.json', $project->root.'/packages/hidden/composer.json');
        expect(fn () => $project->developmentDependencyErrors())->toThrow(RuntimeException::class, 'Symlinked JSON document');
    });
});

it('discovers canonical package database namespaces without treating factories as capabilities', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","Example\\\\Ledger\\\\":"packages/ledger/src/","Example\\\\Ledger\\\\Database\\\\Factories\\\\":"packages/ledger/database/factories"}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/","Example\\\\Ledger\\\\Database\\\\Factories\\\\":"database/factories/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Thing {}',
        'packages/ledger/database/factories/ThingFactory.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Database\\Factories; final class ThingFactory {}',
    ]), function (Project $project): void {
        expect($project->sources())->toHaveCount(2)
            ->and($project->paths())->toContain('packages/ledger/database')
            ->and($project->phpFiles('packages/ledger/database'))->toBe(['packages/ledger/database/factories/ThingFactory.php'])
            ->and(new Architecture($project)->check())->toBe([]);
        $manifest = $project->manifest();
        $manifest['autoload']['psr-4']['Example\\Ledger\\Database\\Factories\\'] = 'database/factories';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Database namespace has no matching capability source');
    });
});

it('requires test namespaces to be development autoload mappings', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","Example\\\\Tests\\\\":"tests/src/","Tests\\\\":"tests/"}}}',
        'tests/src/ExampleTest.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project): void {
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, "Move test namespace Example\\Tests\\ to autoload-dev: composer.json (tests/src).\nMove test namespace Tests\\ to autoload-dev: composer.json (tests).");
        $manifest = $project->manifest();
        $manifest['autoload-dev']['psr-4'] = ['Example\\Tests\\' => 'tests/src/', 'Tests\\' => 'tests/'];
        $manifest['autoload']['psr-4'] = ['App\\' => 'app/'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($project->sources())->toHaveCount(1)
            ->and($project->paths())->toContain('tests');
    });
});

it('keeps cache exclusions stable and does not mistake a PHPStan extension stub for Larastan registration', function (): void {
    duneFixture(duneApp([
        'artisan' => '<?php declare(strict_types=1);',
        'bootstrap/providers.php' => '<?php declare(strict_types=1); return [];',
        'vendor/phpstan/extension-installer/src/GeneratedConfig.php' => '<?php declare(strict_types=1); namespace PHPStan\\ExtensionInstaller; final class GeneratedConfig { public const EXTENSIONS = []; public const NOT_INSTALLED = ["larastan/larastan" => "3.0"]; }',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $before = $installer->managedFiles();
        expect($before['.dune/phpstan.neon'])->not->toContain('../vendor/larastan/larastan/extension.neon');
        mkdir($project->root.'/vendor/larastan/larastan', 0775, true);
        file_put_contents($project->root.'/vendor/larastan/larastan/extension.neon', '');
        $before = $installer->managedFiles();
        expect($before['.dune/phpstan.neon'])->toContain('../vendor/larastan/larastan/extension.neon');
        mkdir($project->root.'/bootstrap/cache');
        file_put_contents($project->root.'/bootstrap/cache/generated.php', '<?php return [];');
        expect($installer->managedFiles())->toBe($before);
        file_put_contents($project->root.'/vendor/phpstan/extension-installer/src/GeneratedConfig.php', '<?php declare(strict_types=1); namespace PHPStan\\ExtensionInstaller; final class GeneratedConfig { public const EXTENSIONS = ["larastan/larastan" => ["extra" => ["includes" => ["extension.neon"]]]]; }');
        expect($installer->managedFiles()['.dune/phpstan.neon'])->not->toContain('../vendor/larastan/larastan/extension.neon');

        rename($project->root.'/vendor', $project->root.'/deps # local');
        $manifest = $project->manifest();
        $manifest['config']['vendor-dir'] = 'deps # local';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        unlink($project->root.'/deps # local/phpstan/extension-installer/src/GeneratedConfig.php');
        expect($installer->managedFiles()['.dune/phpstan.neon'])->toContain('"../deps # local/larastan/larastan/extension.neon"');
    });
});

it('rejects focused and platform-conditional Pest tests', function (): void {
    duneFixture(duneApp([
        'tests/FocusedTest.php' => '<?php declare(strict_types=1); it("focused", function (): void {})->only(); it("conditional", function (): void {})->skipOnCI(); it("platform", function (): void {})->onlyOnLinux();',
        'tests/GroupedTest.php' => '<?php declare(strict_types=1); it("grouped", function (): void { expect(collect(["a" => 1])->only(["a"])->skip(0)->all())->toBe(["a" => 1]); })->group("unit");',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('only()', 'skipOnCI()', 'onlyOnLinux()')
            ->and($errors)->not->toContain('GroupedTest.php');
    });
});

it('isolates package auxiliary runtime files from host application classes', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Thing {}',
        'packages/ledger/config/ledger.php' => '<?php declare(strict_types=1); return \\App\\Models\\User::class;',
        'packages/ledger/database/migrations/2026_01_01_000000_bad.php' => '<?php declare(strict_types=1); \\Illuminate\\Database\\Eloquent\\Model::unguard();',
        'packages/ledger/tests/HostTest.php' => '<?php declare(strict_types=1); use App\\Models\\User; it("uses a host fixture", function (): void {});',
        'config/app.php' => '<?php declare(strict_types=1); return \\App\\Models\\User::class;',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('packages/ledger/config/ledger.php:1 [package-host]')
            ->and($errors)->not->toContain('HostTest.php', 'config/app.php');
    });
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Library; final class Thing {}',
        'config/library.php' => '<?php declare(strict_types=1); return \\App\\Models\\User::class;',
    ], function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('accepts native package adapters and nested namespaces', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"example/ledger":"*","example/ledger-addon":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Contracts/Gateway.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Contracts; interface Gateway {}',
        'packages/ledger/src/Drivers/Gateway.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Drivers; final class Gateway implements \\Example\\Ledger\\Contracts\\Gateway {}',
        'packages/ledger-addon/composer.json' => '{"name":"example/ledger-addon","autoload":{"psr-4":{"Example\\\\Ledger\\\\Addon\\\\":"src/"}}}',
        'packages/ledger-addon/src/Data/Amount.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Addon\\Data; final readonly class Amount {}',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\Example\\Ledger\\Addon\\Data\\Amount $amount) {} }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue { public function __construct(private \\Example\\Ledger\\Drivers\\Gateway $gateway) {} }',
        'app/Platform/Registry.php' => '<?php declare(strict_types=1); namespace App\\Platform; final class Registry { public function get(): string { return \\Example\\Ledger\\Drivers\\Gateway::class; } }',
        'app/Providers/AppServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Providers; final class AppServiceProvider { public function bindings(): array { return [\\Example\\Ledger\\Contracts\\Gateway::class => \\Example\\Ledger\\Drivers\\Gateway::class]; } }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('discovers canonical Larastan configuration directories without importing consumer PHPStan configuration', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","Example\\\\Ledger\\\\":"packages/ledger/src/"}}}',
        'artisan' => '<?php declare(strict_types=1);',
        'vendor/larastan/larastan/extension.neon' => '',
        'pint.json' => '{"preset":"psr12"}',
        'rector.php' => '<?php return [];',
        'config/app.php' => '<?php declare(strict_types=1); return [];',
        'app/Features/Billing/Config/billing.php' => '<?php declare(strict_types=1); return [];',
        'app/Support/Config/hidden.php' => '<?php declare(strict_types=1); return [];',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Thing {}',
        'packages/ledger/config/ledger.php' => '<?php declare(strict_types=1); return ["name" => env("LEDGER_NAME")];',
        'phpstan.neon' => "parameters:\n    level: 0\n    ignoreErrors:\n        - '#.*#'\n",
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $stan = $installer->managedFiles()['.dune/phpstan.neon'];
        expect($stan)->toContain("    configDirectories:\n        - \"%currentWorkingDirectory%/app/Features/Billing/Config\"\n        - \"%currentWorkingDirectory%/config\"\n        - \"%currentWorkingDirectory%/packages/ledger/config\"\n")
            ->toContain('customRulesetUsed: true', OwnershipRule::class)
            ->toContain('level: 8', "identifier: 'missingType.generics'")
            ->not->toContain('#.*#', 'app/Support/Config', '../phpstan.neon');
        $quality = [];
        foreach (['phpstan.neon', 'pint.json', 'rector.php', 'composer.json'] as $path) {
            $quality[$path] = file_get_contents($project->root.'/'.$path);
        }
        $installer->install();
        $installer->install();
        expect($installer->drift())->toBe([])
            ->and(array_keys($installer->managedFiles()))->toBe(['.dune/phpstan.neon']);
        foreach ($quality as $path => $content) {
            expect(file_get_contents($project->root.'/'.$path))->toBe($content);
        }
        mkdir($project->root.'/app/Features/Billing/Config/nested');
        expect($installer->drift())->toBe([]);
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Config/billing.php', '<?php declare(strict_types=1); return ["name" => env("BILLING_NAME")];');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('rejects direct SQL schema mutations outside migrations including auxiliary files', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Actions; use Illuminate\\Database\\ConnectionInterface; final readonly class Write { public function run(ConnectionInterface $db): void { $db->statement("/* setup */ CREATE TYPE state AS ENUM (\'active\')"); $db->unprepared("ALTER TABLE invoices ADD COLUMN state text"); $db->select("DROP TABLE invoices"); (new \Illuminate\Database\Connection(null))->select("SELECT 1"); } }',
        'database/seeders/BadSeeder.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Schema\\Builder; function seed_schema(ConnectionInterface $db, Builder $schema, string $method): void { $db->statement("COMMENT ON TABLE invoices IS NULL"); $schema->{$method}("invoices"); }',
        'database/migrations/2026_01_01_000000_create_state.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Support\\Facades\\DB; return new class extends Migration { public function up(): void { DB::statement("CREATE TYPE state AS ENUM (\'active\')"); } };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'packages/ledger/src/Actions/Write.php', 'database/seeders/BadSeeder.php', 'database/migrations/2026_01_01_000000_create_state.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(4)
            ->and($process->getOutput())->toContain('architecture.schemaMutation', 'BadSeeder.php')
            ->and($process->getOutput())->not->toContain('create_state.php');
    });
});

it('verifies duplicate JSON keys after large string values', function (): void {
    $large = str_repeat('a', 1_000_000);
    $document = json_encode(['value' => $large, 'name' => 'one'], JSON_THROW_ON_ERROR);
    expect(JsonDocument::decode($document, 'large.json'))->toBe(['value' => $large, 'name' => 'one'])
        ->and(fn () => JsonDocument::decode(substr($document, 0, -1).',"name":"two"}', 'large.json'))
        ->toThrow(RuntimeException::class, 'Duplicate JSON key name');
});

it('rejects noncanonical source aliases and dangling symlink roots instead of silently omitting them', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $manifest = $project->manifest();
        $manifest['autoload']['psr-4']['Example\\Alias\\'] = 'app//Features/Billing/';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Unsafe PSR-4 source path');
        $manifest['autoload']['psr-4']['Example\\Alias\\'] = 'dangling/';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        symlink($project->root.'/missing', $project->root.'/dangling');
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Symlinked PSR-4 source path');
        unset($manifest['autoload']['psr-4']['Example\\Alias\\']);
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        symlink($project->root.'/missing-tests', $project->root.'/tests');
        expect(fn () => $project->paths())->toThrow(RuntimeException::class, 'Symlinked auxiliary directory');
    });
});

it('includes Dune evaluation and executable tooling in quality paths without expanding consumer production paths', function (): void {
    duneFixture(duneApp(['tools/evaluation/run.php' => '<?php declare(strict_types=1);', 'bin/dune' => '<?php declare(strict_types=1);', 'bin/test-discovery.php' => '<?php declare(strict_types=1);']), function (Project $project): void {
        expect($project->qualityPaths())->not->toContain('tools/evaluation', 'bin', 'bin/dune');
        $manifest = $project->manifest();
        $manifest['name'] = 'aiarmada/dune';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($project->qualityPaths())->toContain('tools/evaluation', 'bin', 'bin/dune')
            ->and($project->paths())->not->toContain('tools/evaluation', 'bin', 'bin/dune');
    });
});

it('canonicalizes an aliased project root without accepting internal symlinks', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $alias = $project->root.'-alias';
        symlink($project->root, $alias);
        try {
            $aliased = new Project($alias.'/');
            expect($aliased->root)->toBe($project->root)
                ->and($aliased->sources())->toBe($project->sources())
                ->and(new Architecture($aliased)->check())->toBe([]);
            symlink($project->root.'/app/Features/Billing/Actions/Issue.php', $project->root.'/app/Features/Billing/Actions/Alias.php');
            expect(fn () => new Architecture($aliased)->check())->toThrow(RuntimeException::class, 'Symlinked');
        } finally {
            unlink($alias);
        }
    });
    expect(fn () => new Project(sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(8))))->toThrow(RuntimeException::class, 'Invalid project directory');
});

it('rejects PHPCS disable and ignore directives even in permitted contract docblocks', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $path = $project->root.'/app/Features/Billing/Api/InvoiceId.php';
        expect(implode("\n", new Architecture($project)->check()))->not->toContain('[no-suppression]');

        foreach (['phpcs:disable', 'phpcs:ignore'] as $directive) {
            file_put_contents($path, '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; /** @param string $id '.$directive.' */ final readonly class InvoiceId { public function __construct(public string $id) {} }');
            expect(implode("\n", new Architecture($project)->check()))->toContain('[no-suppression]');
        }
    });
});

it('accepts contract annotations and manifest-backed feature configuration without permitting suppressions', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Config/billing.php' => '<?php declare(strict_types=1); return ["enabled" => env("BILLING_ENABLED")];',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; /** @phpstan-type Payload array{id: int} */ final readonly class Issue { /** @throws \\RuntimeException */ public function handle(): void {} }',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; /** @mixin \\Illuminate\\Database\\Eloquent\\Builder */ final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { /** @use \\Illuminate\\Database\\Eloquent\\Factories\\HasFactory<\\Database\\Factories\\InvoiceFactory> */ protected $table = "invoices"; }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toBe('');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue { /** @throws \\RuntimeException @phpstan-ignore-next-line */ public function handle(): void { env("BILLING_ENABLED"); } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[no-suppression]');
    });
});

it('keeps read-through cache and unresolved pivot mutations subject to resource ownership', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices","table:invoice_tags","store:billing"]}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Support\\Facades\\Cache; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { Cache::store("billing")->remember("key", 60, static fn (): int => 1); \\Illuminate\\Support\\Facades\\DB::table("invoice_tags")->insert(["invoice_id" => 1, "tag_id" => 2]); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Support\\Facades\\Cache; use Illuminate\\Contracts\\Cache\\Repository; final readonly class Bad { public function run(Repository $cache): void { $cache->remember("key", 60, static fn (): int => 1); $cache->rememberForever("key", static fn (): int => 1); Cache::store("billing")->put("key", 1); } }',
        'app/Features/Billing/Persistence/Pivot.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Persistence; use Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany; final readonly class Pivot { public function run(BelongsToMany $relation): void { $relation->sync([1, 2]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php', 'app/Features/Billing/Persistence/Pivot.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(3)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'Bad.php', 'Pivot.php')
            ->and($process->getOutput())->not->toContain('Issue.php');
    });
});

it('requires effective Laravel table accessors for inferred model write ownership', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/CustomBase.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; abstract class CustomBase extends \\Illuminate\\Database\\Eloquent\\Model { public function getTable(): string { return "other"; } }',
        'app/Features/Billing/Models/InheritedInvoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class InheritedInvoice extends CustomBase { protected $table = "invoices"; }',
        'app/Features/Billing/Models/CustomTable.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; trait CustomTable { public function getTable(): string { return "other"; } }',
        'app/Features/Billing/Models/TraitInvoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class TraitInvoice extends \\Illuminate\\Database\\Eloquent\\Model { use CustomTable; protected $table = "invoices"; }',
        'app/Features/Billing/Models/SetterBase.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; abstract class SetterBase extends \\Illuminate\\Database\\Eloquent\\Model { public function setTable($table) { return parent::setTable("other"); } }',
        'app/Features/Billing/Models/SetterInvoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class SetterInvoice extends SetterBase { protected $table = "invoices"; }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\{Invoice,InheritedInvoice,TraitInvoice,SetterInvoice}; final readonly class Issue { public function run(Invoice $valid, InheritedInvoice $inherited, TraitInvoice $trait, SetterInvoice $setter): void { $valid->save(); $inherited->save(); $trait->save(); $setter->save(); } public function fresh(): void { (new Invoice)->save(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner.unknown', 'architecture.writeOwner.unknown', 'architecture.writeOwner.unknown', 'architecture.writeOwner.unknown']);
    });
});

it('checks recognized auxiliary writes without imposing transaction placement', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { \\Illuminate\\Support\\Facades\\DB::table("invoices")->insert(["id" => 1]); } }',
        'database/seeders/GoodSeeder.php' => '<?php declare(strict_types=1); use App\\Features\\Billing\\Actions\\Issue; use Illuminate\\Database\\Query\\Builder; function seed_owned(Issue $issue, Builder $query): void { $issue->run($query); }',
        'database/seeders/BadSeeder.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Query\\Builder; function seed_direct(ConnectionInterface $db, Builder $query): void { $query->from("invoices")->insert(["id" => 1]); $db->transaction(static fn (): int => 1); }',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Actions/Record.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Actions; final readonly class Record {}',
        'packages/ledger/database/factories/BadFactory.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Query\\Builder; function factory_direct(Builder $query): void { $query->from("invoices")->delete(); }',
        'database/migrations/2026_01_01_000000_seed_initial.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Support\\Facades\\DB; return new class extends Migration { public function up(): void { DB::table("invoices")->insert(["id" => 1]); } };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'database', 'packages/ledger/database'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['totals']['file_errors'])->toBe(2)
            ->and($process->getOutput())->toContain('architecture.writeOwner.unknown', 'BadSeeder.php', 'BadFactory.php')
            ->and($process->getOutput())->not->toContain('GoodSeeder.php', 'seed_initial.php', 'Issue.php');
    });
});

it('distinguishes a Testbench artisan symlink from a Laravel application', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/monorepo","require-dev":{"orchestra/testbench":"^11.0"},"autoload":{"psr-4":{"Example\\\\One\\\\":"packages/one/src/"}}}',
        'packages/one/composer.json' => '{"name":"example/one","autoload":{"psr-4":{"Example\\\\One\\\\":"src/"}}}',
        'packages/one/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\One; final class Thing {}',
    ], function (Project $project): void {
        symlink('vendor/bin/testbench', $project->root.'/artisan');
        expect($project->isLaravelApplication())->toBeFalse()
            ->and($project->sources())->toHaveCount(1);
        unlink($project->root.'/artisan');
        symlink('untrusted.php', $project->root.'/artisan');
        expect(fn () => $project->isLaravelApplication())->toThrow(RuntimeException::class, 'Unsupported artisan symlink');
    });
});

it('does not generate or overwrite consumer workflows, including a workflow named dune.yml', function (): void {
    duneFixture(duneApp([
        '.github/workflows/quality.yml' => 'consumer-owned',
        '.github/workflows/dune.yml' => 'also-consumer-owned',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect($installer->managedFiles())->not->toHaveKey('.github/workflows/dune.yml');
        $installer->install();
        expect($installer->drift())->toBe([])
            ->and(file_get_contents($project->root.'/.github/workflows/quality.yml'))->toBe('consumer-owned')
            ->and(file_get_contents($project->root.'/.github/workflows/dune.yml'))->toBe('also-consumer-owned');
    });
});

it('previews native feature scaffolds without overwriting consumer code', function (): void {
    duneFixture(duneApp(['artisan' => '<?php declare(strict_types=1);']), function (Project $project): void {
        $scaffolder = new Scaffolder($project);
        $feature = $scaffolder->feature('app', 'Shipping');
        expect($scaffolder->plan($feature, false))->toHaveCount(2)
            ->and(is_dir($project->root.'/app/Features/Shipping'))->toBeFalse();
        expect($scaffolder->plan($feature, true))->toHaveCount(2)
            ->and($scaffolder->plan($feature, true))->toBe([])
            ->and(new Architecture($project)->check())->toBe([])
            ->and(is_dir($project->root.'/app/Platform'))->toBeFalse()
            ->and($feature['app/Features/Shipping/FeatureServiceProvider.php'])->toContain('extends ServiceProvider');
        file_put_contents($project->root.'/app/Features/Shipping/FeatureServiceProvider.php', 'consumer content');
        expect(fn () => $scaffolder->plan($feature, true))->toThrow(RuntimeException::class, 'Scaffold collision')
            ->and(file_get_contents($project->root.'/app/Features/Shipping/FeatureServiceProvider.php'))->toBe('consumer content')
            ->and(file_get_contents($project->root.'/app/Features/Shipping/feature.json'))->toBe($feature['app/Features/Shipping/feature.json']);
    });
});

it('scans an explicitly configured nested Laravel host alongside monorepo packages', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/monorepo","autoload":{"psr-4":{"App\\\\":"host/app/"}},"require-dev":{"orchestra/testbench":"^11.0"},"extra":{"dune":{"workspace":{"members":["host"]}}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\Ledger; final class Thing {}',
        'host/composer.json' => '{"name":"example/host","autoload":{"psr-4":{"App\\\\":"app/","Database\\\\Factories\\\\":"database/factories/"}}}',
        'host/artisan' => '<?php declare(strict_types=1);',
        'vendor/larastan/larastan/extension.neon' => '',
        'host/app/Platform/Thing.php' => '<?php declare(strict_types=1); namespace App\Platform; final class Thing {}',
        'host/config/example.php' => '<?php declare(strict_types=1); return ["name" => env("EXAMPLE")];',
        'host/bootstrap/cache/services.php' => '<?php return [];',
        'host/tests/HostTest.php' => '<?php declare(strict_types=1);',
    ], function (Project $project): void {
        expect($project->applicationDirectories())->toBe(['host'])
            ->and($project->applicationPath())->toBe($project->root.'/host')
            ->and(array_column($project->sources(), 'path'))->toContain('host/app', 'packages/ledger/src')
            ->and($project->paths())->toContain('host/config', 'host/bootstrap', 'host/tests')
            ->and($project->phpFiles('host/bootstrap'))->toBe([])
            ->and(new Architecture($project)->check())->toBe([])
            ->and(new Installer($project)->managedFiles()['.dune/phpstan.neon'])->toContain('host/config');
        file_put_contents($project->root.'/host/config/example.php', '<?php return [];');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('scaffolds a focused package provider without introducing a modular platform', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/quotes","autoload":{"psr-4":{"Example\\\\Quotes\\\\":"src/"}}}',
        'src/Actions/Quote.php' => '<?php declare(strict_types=1); namespace Example\Quotes\Actions; final readonly class Quote {}',
    ], function (Project $project): void {
        $scaffolder = new Scaffolder($project);
        $files = $scaffolder->focusedPackage('src', 'Quotes');
        expect($scaffolder->plan($files, false))->toBe(['src/QuotesServiceProvider.php' => 'create'])
            ->and(is_file($project->root.'/src/QuotesServiceProvider.php'))->toBeFalse();
        $scaffolder->plan($files, true);
        expect(is_dir($project->root.'/src/Platform'))->toBeFalse()
            ->and(new Architecture($project)->check())->toBe([]);
    });
});

it('accepts canonical nested host database mappings and rejects unrelated or symlinked targets', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/monorepo","extra":{"dune":{"workspace":{"members":["host"]}}},"autoload":{"psr-4":{"Database\\\\Factories\\\\":"host/database/factories/","Database\\\\Seeders\\\\":"host/database/seeders"}}}',
        'host/composer.json' => '{"name":"example/host","autoload":{"psr-4":{"App\\\\":"app/","Database\\\\Factories\\\\":"database/factories/","Database\\\\Seeders\\\\":"database/seeders/"}}}',
        'host/artisan' => '',
        'host/app/Platform/Thing.php' => '<?php declare(strict_types=1); namespace App\Platform; final class Thing {}',
        'host/database/factories/ExampleFactory.php' => '<?php declare(strict_types=1); namespace Database\Factories; final class ExampleFactory {}',
        'host/database/seeders/ExampleSeeder.php' => '<?php declare(strict_types=1); namespace Database\Seeders; final class ExampleSeeder {}',
    ], function (Project $project): void {
        expect(array_column($project->sources(), 'path'))->toBe(['host/app'])
            ->and($project->paths())->toContain('host/database')
            ->and(new Architecture($project)->check())->toBe([]);
        $manifest = $project->manifest();
        $manifest['autoload']['psr-4']['Database\\Factories\\'] = 'other/database/factories/';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Noncanonical Laravel database namespace mapping');
        $manifest['autoload']['psr-4']['Database\\Factories\\'] = 'host/database/factories/';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        rename($project->root.'/host/database/factories', $project->root.'/host/database/moved');
        symlink('moved', $project->root.'/host/database/factories');
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Noncanonical Laravel database namespace mapping');
    });
});

it('rejects missing trailing PSR-4 slashes, non-PHP classmap files, unknown manifest keys and symlinked source entries', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App":"app/"}}}',
    ]), function (Project $project): void {
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Dune requires a nonempty canonical PSR-4 namespace');
    });

    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"},"classmap":["app/Legacy/"]}}',
        'app/Legacy/script.inc' => '<?php echo 1;',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Unsupported Composer classmap file extension');
    });

    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[],"unknownKey":true}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid feature manifest');
    });

    duneFixture(duneApp([
        'app/Features/Billing/Actions/Other.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; final readonly class Other {}',
    ]), function (Project $project): void {
        unlink($project->root.'/app/Features/Billing/Actions/Issue.php');
        symlink($project->root.'/app/Features/Billing/Actions/Other.php', $project->root.'/app/Features/Billing/Actions/Issue.php');
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Symlinked source entry');
    });
});

it('generates Pint-clean native scaffolds in each source root and validates metadata', function (): void {
    duneFixture([
        'composer.json' => json_encode([
            'name' => 'example/monorepo',
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'app/',
                    'Example\\Ledger\\' => 'packages/ledger/src/',
                    'Zeta\\Orders\\' => 'packages/zeta/src/',
                    'Example\\Quotes\\' => 'packages/quotes/src/',
                ],
            ],
        ], JSON_THROW_ON_ERROR),
        'artisan' => '<?php declare(strict_types=1);',
        'app/Host/Keep.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Host;\n\nfinal class Keep {}\n",
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Example\\Ledger;\n\nfinal class Thing {}\n",
        'packages/zeta/composer.json' => '{"name":"example/zeta","autoload":{"psr-4":{"Zeta\\\\Orders\\\\":"src/"}}}',
        'packages/zeta/src/Thing.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Zeta\\Orders;\n\nfinal class Thing {}\n",
        'packages/quotes/composer.json' => '{"name":"example/quotes","autoload":{"psr-4":{"Example\\\\Quotes\\\\":"src/"}}}',
        'packages/quotes/src/Actions/Quote.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Example\\Quotes\\Actions;\n\nfinal readonly class Quote {}\n",
    ], function (Project $project): void {
        new Installer($project)->install();
        $scaffolder = new Scaffolder($project);
        $scaffolder->plan($scaffolder->feature('app/', 'Orders'), true);
        $scaffolder->plan($scaffolder->feature('packages/zeta/src/', 'Orders'), true);
        $scaffolder->plan($scaffolder->focusedPackage('packages/quotes/src/', 'Quotes'), true);

        expect(new Architecture($project)->check())->toBe([]);

        $pint = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/pint', '--test', '-v', '--preset=laravel'], $project->root);
        $pint->mustRun();

        $path = $project->root.'/app/Features/Orders/feature.json';
        $good = file_get_contents($path);
        foreach (['{"schema":1,"schema":1,"name":"Orders","owns":[]}', '{"schema":1,"name":"Orders","owns":[],"unknown":1}'] as $invalid) {
            file_put_contents($path, $invalid);
            expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class);
        }
        unlink($path);
        file_put_contents($project->root.'/target.json', $good);
        symlink($project->root.'/target.json', $path);
        expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class);
        unlink($path);
        file_put_contents($path, $good);
        expect(new Architecture($project)->check())->toBe([])
            ->and(is_dir($project->root.'/app/Platform'))->toBeFalse()
            ->and(is_dir($project->root.'/packages/zeta/src/Platform'))->toBeFalse();
    });
});

it('enforces focused-package SQL boundaries, non-Migration exclusions in migrations dir and conservative SQL read checks', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/feature.json' => '{"schema":1,"name":"Ledger","owns":["table:entries"]}',
        'packages/ledger/src/Actions/LedgerWrite.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Actions; use Illuminate\Support\Facades\DB; final readonly class LedgerWrite { public function ok(): void { DB::table("entries")->insert(["id" => 1]); } public function bad(): void { DB::statement("DELETE FROM entries"); } }',
        'database/migrations/2026_01_01_000001_bad_closure.php' => '<?php declare(strict_types=1); use Illuminate\Database\ConnectionInterface; return static function (ConnectionInterface $db): void { $db->table("invoices")->delete(); };',
        'database/migrations/2026_01_01_000002_bad_class.php' => '<?php declare(strict_types=1); use Illuminate\Database\ConnectionInterface; return new class { public function up(ConnectionInterface $db): void { $db->table("invoices")->delete(); } };',
        'app/Features/Billing/Queries/SqlRead.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use Illuminate\Support\Facades\DB;
final readonly class SqlRead {
    public function ok(): void {
        (new \Illuminate\Database\Connection(null))->select('SELECT * FROM invoices FOR UPDATE');
        (new \Illuminate\Database\Connection(null))->select('WITH x AS (SELECT 1) SELECT * FROM x');
        (new \Illuminate\Database\Connection(null))->select('SELECT replace(?, ?, ?)', ['sample', 's', 'S']);
    }
    public function bad(): void {
        DB::select('WITH x AS (DELETE FROM invoices RETURNING *) SELECT * FROM x');
        DB::select('REPLACE INTO invoices VALUES (1)');
        DB::select('SELECT 1; DELETE FROM invoices');
        DB::select('EXPLAIN ANALYZE DELETE FROM invoices');
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration='.duneOwnershipConfig($project),
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress',
            'packages/ledger/src/Actions/LedgerWrite.php',
            'database/migrations/2026_01_01_000001_bad_closure.php',
            'database/migrations/2026_01_01_000002_bad_class.php',
            'app/Features/Billing/Queries/SqlRead.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and($files[$project->root.'/packages/ledger/src/Actions/LedgerWrite.php']['messages'] ?? [])->toHaveCount(1)
            ->and($files[$project->root.'/database/migrations/2026_01_01_000001_bad_closure.php']['messages'] ?? [])->toHaveCount(1)
            ->and($files[$project->root.'/database/migrations/2026_01_01_000002_bad_class.php']['messages'] ?? [])->toHaveCount(1)
            ->and($files[$project->root.'/app/Features/Billing/Queries/SqlRead.php']['messages'] ?? [])->toHaveCount(4);
    });
});

it('rejects classmap and PSR-4 vendor path bypasses', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/lib","autoload":{"psr-4":{"Probe\\\\":"src/"}}}',
        'src/vendor/Mapped.php' => "<?php\nnamespace Probe\\vendor;\nfinal class Wrong {}\n",
    ], function (Project $project): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain('src/vendor/Mapped.php:3 [namespace-path]');

        file_put_contents($project->root.'/composer.json', '{"name":"example/lib","autoload":{"psr-4":{"Probe\\\\":"src/"},"classmap":["src/"]}}');
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Excluded directory in production autoload classmap');

        file_put_contents($project->root.'/composer.json', '{"name":"example/lib","autoload":{"psr-4":{"Probe\\\\":"src/"},"files":["src/vendor/Mapped.php"]}}');
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Unsafe production autoload files: composer.json');
    });
});

it('reports structured architecture findings and does not let filters hide failures', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Wrong.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; final class Other {}',
    ]), function (Project $project): void {
        $command = [PHP_BINARY, dirname(__DIR__).'/bin/dune'];
        $process = new Process([...$command, 'diagnose', '--json', '--architecture-only', '--rule=namespace-path'], $project->root);
        expect($process->run())->toBe(1);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $finding = $report['findings'][0];
        expect($report['schema'])->toBe(1)
            ->and($report['scope'])->toBe('architecture-only')
            ->and($report['status'])->toBe('violations')
            ->and($report['total_findings'])->toBe(1)
            ->and($finding['rule'])->toBe('namespace-path')
            ->and($finding['file'])->toBe('app/Features/Billing/Actions/Wrong.php')
            ->and($finding['feature'])->toBe('App\Features\Billing')
            ->and($finding['manifest'])->toBe('app/Features/Billing/feature.json')
            ->and($finding['auto_fixable'])->toBeFalse();
        $explain = new Process([...$command, 'explain', $finding['id'], '--architecture-only'], $project->root);
        expect($explain->run())->toBe(1)
            ->and(json_decode($explain->getOutput(), true, 512, JSON_THROW_ON_ERROR)['findings'])->toBe([$finding]);
        $filtered = new Process([...$command, 'diagnose', '--architecture-only', '--feature=Unknown'], $project->root);
        expect($filtered->run())->toBe(1)
            ->and(json_decode($filtered->getOutput(), true, 512, JSON_THROW_ON_ERROR)['selected_findings'])->toBe(0);
        $fqcn = new Process([...$command, 'diagnose', '--architecture-only', '--feature=App\Features\Billing'], $project->root);
        expect($fqcn->run())->toBe(1)
            ->and(json_decode($fqcn->getOutput(), true, 512, JSON_THROW_ON_ERROR)['findings'])->toBe([$finding]);
        $stale = new Process([...$command, 'explain', 'DUNE-'.str_repeat('0', 64), '--architecture-only'], $project->root);
        expect($stale->run())->toBe(2)
            ->and(json_decode($stale->getOutput(), true, 512, JSON_THROW_ON_ERROR)['selected_findings'])->toBe(0);
        foreach ([['explain', 'invalid'], ['diagnose', '--json', '--json'], ['diagnose', '--rule=manifest', '--rule=manifest']] as $arguments) {
            $invalid = new Process([...$command, ...$arguments], $project->root);
            expect($invalid->run())->toBe(2)
                ->and($invalid->getOutput())->toBe('')
                ->and($invalid->getErrorOutput())->toContain('Usage: dune');
        }
    });
});

it('enriches PHPStan ownership findings from the catalog without inventing owners', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $path = $project->root.'/app/Features/Billing/Actions/Issue.php';
        $json = json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 2],
            'files' => [$path => ['errors' => 2, 'messages' => [
                ['message' => 'Unresolved durable mutation of table:invoices. Caller: App\Features\Billing\Actions\Issue. table:invoices: owner App\Features\Billing. Manifest: app/Features/Billing/feature.json.', 'line' => 3, 'identifier' => 'architecture.writeOwner.unknown', 'metadata' => ['resources' => ['table:invoices'], 'reason' => 'unconfirmed_target']],
                ['message' => 'Unresolved durable mutation of an unresolved resource. table:invoices: owner invented.', 'line' => 4, 'identifier' => 'architecture.writeOwner.unknown'],
            ]]],
            'errors' => [],
        ], JSON_THROW_ON_ERROR);
        $result = $diagnostics->phpstan($json, 1);
        expect($result['blockers'])->toBe([])
            ->and($result['findings'][0]['resources'][0]['owner']['feature_id'])->toBe('app/Features/Billing')
            ->and($result['findings'][0]['resolution'])->toBe('ownership_proof_required')
            ->and($result['findings'][0]['resources'][0]['relationship'])->toBe('same_feature')
            ->and($result['findings'][0]['reason'])->toBe('unconfirmed_target')
            ->and($result['findings'][1])->not->toHaveKey('reason')
            ->and($result['findings'][1]['resources'])->toBe([])
            ->and($result['findings'][1]['resolution'])->toBe('ownership_proof_required');
        expect(fn () => $diagnostics->phpstan('{"files":[],"errors":[],"totals":{"errors":0,"file_errors":1}}', 1))->toThrow(RuntimeException::class);
        expect($diagnostics->phpstan('{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}', 1)['blockers'])->not->toBeEmpty()
            ->and($diagnostics->phpstan('{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}', 2)['blockers'])->not->toBeEmpty()
            ->and($diagnostics->phpstan('{"files":[],"errors":["analysis failure"],"totals":{"errors":1,"file_errors":0}}', 1)['blockers'])->toBe(['analysis failure'])
            ->and($diagnostics->phpstan($json, 0)['blockers'])->not->toBeEmpty();
    });
});

it('preserves distinct model candidates on the same diagnostic line', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $path = $project->root.'/app/Features/Billing/Actions/Issue.php';
        $message = ['message' => 'Unresolved durable mutation of an unresolved resource.', 'line' => 3, 'identifier' => 'architecture.writeOwner.unknown', 'metadata' => ['resources' => [], 'reason' => 'unresolved_model_table', 'model_candidate' => 'App\\First']];
        $second = $message;
        $second['metadata']['model_candidate'] = 'App\\Second';
        $report = ['totals' => ['errors' => 0, 'file_errors' => 2], 'files' => [$path => ['errors' => 2, 'messages' => [$message, $second]]], 'errors' => []];
        $result = $diagnostics->phpstan(json_encode($report, JSON_THROW_ON_ERROR), 1);
        expect($result['blockers'])->toBe([])
            ->and(array_unique(array_column($result['findings'], 'id')))->toHaveCount(2)
            ->and(array_column($result['findings'], 'model_candidate'))->toBe(['App\\First', 'App\\Second'])
            ->and($diagnostics->report($result['findings'], [], ['phpstan'])['unknowns'])->toBe(2);
        $report['files'][$path]['messages'][0]['metadata']['reason'] = 'confirmed_foreign_write';
        expect(fn () => $diagnostics->phpstan(json_encode($report, JSON_THROW_ON_ERROR), 1))->toThrow(RuntimeException::class, 'Invalid PHPStan ownership reason metadata.');
        $report['files'][$path]['messages'][0]['metadata']['reason'] = 'unresolved_model_table';
        $report['files'][$path]['messages'][0]['metadata']['model_candidate'] = [];
        expect(fn () => $diagnostics->phpstan(json_encode($report, JSON_THROW_ON_ERROR), 1))->toThrow(RuntimeException::class, 'Invalid PHPStan model candidate metadata.');
        $report['files'][$path]['messages'][0]['metadata']['model_candidate'] = 'App\\First';
        $report['files'][$path]['messages'][0]['metadata']['pivot_candidate'] = ['model' => 'App\\First', 'relation' => 'items', 'table' => null, 'config_keys' => []];
        expect($diagnostics->phpstan(json_encode($report, JSON_THROW_ON_ERROR), 1)['findings'][0]['pivot_candidate']['table'])->toBeNull();
        $report['files'][$path]['messages'][0]['metadata']['pivot_candidate']['table'] = '';
        expect(fn () => $diagnostics->phpstan(json_encode($report, JSON_THROW_ON_ERROR), 1))->toThrow(RuntimeException::class, 'Invalid PHPStan pivot candidate metadata.');
    });
});

it('reports a blocked catalog without declaring architecture or ownership clean', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{}}',
    ]), function (Project $project): void {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(2);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['status'])->toBe('blocked')
            ->and($report['checks'])->not->toContain('architecture', 'phpstan')
            ->and(array_column($report['blockers'], 'check'))->toContain('catalog', 'architecture', 'phpstan');
    });
});

it('does not require a verification map where the existing static gate does not require one', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--architecture-only'], $project->root);
        expect($process->run())->toBe(0);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['status'])->toBe('clean')
            ->and($report['findings'])->toBe([])
            ->and($report['checks'])->not->toContain('feature-map');
    });
});

it('distinguishes foreign resource ownership from unassociated resources and undeclared targets', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
    ]), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $file = $project->root.'/app/Features/Shipping/Actions/Dispatch.php';
        $messages = [
            ['message' => 'Durable resource table:invoices belongs to App\Features\Billing. Delegate through its public API. Caller: App\Features\Shipping\Actions\Dispatch. table:invoices: owner App\Features\Billing. Manifest: app/Features/Billing/feature.json.', 'line' => 5, 'identifier' => 'architecture.writeOwner', 'metadata' => ['resources' => ['table:invoices']]],
            ['message' => 'Unresolved durable mutation of table:missing. Caller: App\Features\Shipping\Actions\Dispatch. table:missing: no declared owner.', 'line' => 6, 'identifier' => 'architecture.writeOwner.unknown', 'metadata' => ['resources' => ['table:missing']]],
        ];
        $report = $diagnostics->phpstan(json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 2],
            'files' => [$file => ['errors' => 2, 'messages' => $messages]],
            'errors' => [],
        ], JSON_THROW_ON_ERROR), 1);
        expect($report['findings'][0]['resolution'])->toBe('delegate_via_public_api')
            ->and($report['findings'][0]['resources'][0]['relationship'])->toBe('foreign_feature')
            ->and($report['findings'][1]['resolution'])->toBe('ownership_proof_required')
            ->and($report['findings'][1]['resources'][0]['owner'])->toBeNull();
    });
});

it('retains unsuccessful process output and exit status behind the process driver boundary', function (): void {
    $driver = new ProcessRunner;
    expect($driver->capture([PHP_BINARY, '-r', 'echo "ok";'], dirname(__DIR__), []))->toBe('ok');

    try {
        $driver->capture([PHP_BINARY, '-r', 'echo "diagnostic"; fwrite(STDERR, "failure reason"); exit(1);'], dirname(__DIR__), []);
    } catch (ProcessFailure $failure) {
        expect($failure->output)->toBe('diagnostic')
            ->and($failure->exitStatus)->toBe(1)
            ->and($failure->errorOutput)->toBe('failure reason')
            ->and($failure->diagnosticDetail())->toContain('status 1', 'failure reason');

        return;
    }

    throw new RuntimeException('A failed process must not be reported as successful.');
});

it('reports unassociated outside-feature writes and normalizes paths', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $file = $project->root.'/app/Platform/Bad.php';
        $message = ['message' => 'Unresolved durable mutation of table:invoices. Caller: App\Platform\Bad. table:invoices: owner App\Features\Billing. Manifest: app/Features/Billing/feature.json. Delegate table:invoices through the owning feature public API.', 'line' => 7, 'identifier' => 'architecture.writeOwner.unknown', 'metadata' => ['resources' => ['table:invoices']]];
        foreach ([$file, str_replace('/', '\\', $file)] as $path) {
            $report = $diagnostics->phpstan(json_encode([
                'totals' => ['errors' => 0, 'file_errors' => 1],
                'files' => [$path => ['errors' => 1, 'messages' => [$message]]],
                'errors' => [],
            ], JSON_THROW_ON_ERROR), 1);
            $finding = $report['findings'][0];
            expect($finding['file'])->toBe('app/Platform/Bad.php')
                ->and($finding['feature'])->toBeNull()
                ->and($finding['resources'][0]['relationship'])->toBe('outside_feature')
                ->and($finding['resolution'])->toBe('ownership_proof_required');
        }
    });
});

it('preserves PHPStan crash details while blocking an invalid report', function (): void {
    duneFixture(duneApp([
        'vendor/autoload.php' => '<?php',
        'vendor/phpstan/phpstan/phpstan.phar' => '<?php fwrite(STDERR, "simulated PHPStan fatal"); exit(2);',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(2);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $blockers = array_values(array_filter($report['blockers'], static fn (array $blocker): bool => $blocker['check'] === 'phpstan'));
        expect($report['status'])->toBe('blocked')
            ->and($report['checks'])->not->toContain('phpstan')
            ->and($blockers[0]['message'])->toContain('status 2', 'simulated PHPStan fatal');
    });
});

it('pins the architecture and verification-map producer formats and fails closed on an unknown format', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Wrong.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; final class Other {}',
        'verify/feature-map/invalid.md' => '# Invalid map',
    ]), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $messages = array_merge(new Architecture($project)->check(), VerificationMap::check($project));
        $findings = $diagnostics->architecture($messages);
        expect($findings)->toHaveCount(count($messages))
            ->and(array_column($findings, 'rule'))->toContain('namespace-path', 'feature-map');
        foreach ($findings as $index => $finding) {
            $location = $finding['file'].($finding['line'] === null ? '' : ':'.$finding['line']);
            expect($location.' ['.$finding['rule'].'] '.$finding['message'])->toBe($messages[$index]);
        }
        expect(fn () => $diagnostics->architecture([...$messages, 'unrecognized producer output']))->toThrow(RuntimeException::class);
    });
});

it('keeps malformed project manifests in the structured blocked-report path', function (): void {
    duneFixture(['composer.json' => '{invalid'], function (Project $project): void {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(2);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['status'])->toBe('blocked')
            ->and(array_column($report['blockers'], 'check'))->toContain('catalog', 'doctor', 'phpstan')
            ->and($report['checks'])->not->toContain('architecture', 'phpstan');
    });
});

it('preserves process details for valid but blocked PHPStan JSON and falls back when stderr is empty', function (): void {
    duneFixture(duneApp([
        'vendor/autoload.php' => '<?php',
        'vendor/phpstan/phpstan/phpstan.phar' => '<?php echo \'{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}\'; fwrite(STDERR, "analysis terminated"); exit(2);',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(2);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['status'])->toBe('blocked')
            ->and(implode(' ', array_column($report['blockers'], 'message')))->toContain('status 2', 'analysis terminated');
    });

    $failure = new ProcessFailure('fallback failure', '', 2, '', new RuntimeException('failure'));
    expect($failure->diagnosticDetail())->toContain('status 2', 'fallback failure');
    $failure = new ProcessFailure('failure', '', 2, 'root cause '.str_repeat('x', 5000)."\xFF".'tail', new RuntimeException('failure'));
    expect(strlen($failure->diagnosticDetail()))->toBeLessThan(4200)
        ->and(json_encode($failure->diagnosticDetail(), JSON_THROW_ON_ERROR))->toContain('root cause', 'tail');
});

it('keeps clean diagnostic stdout separate from successful PHPStan stderr warnings', function (): void {
    duneFixture(duneApp([
        'vendor/autoload.php' => '<?php',
        'vendor/phpstan/phpstan/phpstan.phar' => '<?php echo \'{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}\'; fwrite(STDERR, "analysis warning");',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(0)
            ->and($process->getErrorOutput())->toContain('analysis warning');
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['status'])->toBe('clean')
            ->and($report['checks'])->toContain('phpstan');
    });
});

it('discovers exact Composer workspace members through the same source and auxiliary inventory', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","autoload":{"psr-4":{"Example\\\\Root\\\\":"src/"}},"extra":{"dune":{"workspace":{"members":["modules/nested/billing","packages/audit","modules/nested/billing"]}}}}',
        'src/Root.php' => '<?php declare(strict_types=1); namespace Example\Root; class Root {}',
        'packages/audit/composer.json' => '{"name":"example/audit","autoload":{"psr-4":{"Example\\\\Audit\\\\":"src/"}}}',
        'packages/audit/src/Audit.php' => '<?php declare(strict_types=1); namespace Example\Audit; class Audit {}',
        'modules/nested/billing/composer.json' => '{"name":"example/billing","autoload":{"psr-4":{"Example\\\\Billing\\\\":"lib/"}}}',
        'modules/nested/billing/lib/Invoice.php' => '<?php declare(strict_types=1); namespace Example\Billing; class Invoice {}',
        'modules/nested/billing/config/billing.php' => '<?php declare(strict_types=1); return [];',
        'modules/ignored/composer.json' => '{"name":"example/ignored","autoload":{"psr-4":{"Example\\\\Ignored\\\\":"src/"}}}',
        'modules/ignored/src/Ignored.php' => '<?php declare(strict_types=1); namespace Example\Ignored; class Ignored {}',
    ], function (Project $project): void {
        $sources = array_column($project->sources(), 'path');
        sort($sources, SORT_STRING);
        expect($sources)->toBe(['modules/nested/billing/lib', 'packages/audit/src', 'src'])
            ->and($project->paths())->toContain('modules/nested/billing/config')
            ->and(array_keys($project->autoloadFilesByManifest()))->toContain('', 'modules/nested/billing', 'packages/audit');
    });
});

it('rejects unsafe, missing and malformed workspace member declarations', function (string $workspace, string $message): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","autoload":{"psr-4":{"Example\\\\Root\\\\":"src/"}},"extra":{"dune":{"workspace":'.$workspace.'}}}',
        'src/Root.php' => '<?php declare(strict_types=1); namespace Example\Root; class Root {}',
    ], function (Project $project) use ($message): void {
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, $message);
    });
})->with([
    ['null', 'workspace must be an object'],
    ['{"members":{}}', 'members must be a list'],
    ['{"members":null}', 'members must be a list'],
    ['{"members":[42]}', 'Unsafe workspace member directory'],
    ['{"members":["../outside"]}', 'Unsafe workspace member directory'],
    ['{"members":["/absolute"]}', 'Unsafe workspace member directory'],
    ['{"members":["modules/*"]}', 'Unsafe workspace member directory'],
    ['{"members":["modules//billing"]}', 'Unsafe workspace member directory'],
    ['{"members":["modules/vendor/billing"]}', 'Unsafe workspace member directory'],
    ['{"members":["modules/missing"]}', 'Missing or symlinked workspace member manifest'],
]);

it('rejects a symlinked explicitly declared workspace member', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","autoload":{"psr-4":{"Example\\\\Root\\\\":"src/"}},"extra":{"dune":{"workspace":{"members":["modules/linked"]}}}}',
        'src/Root.php' => '<?php declare(strict_types=1); namespace Example\Root; class Root {}',
        'modules/billing/composer.json' => '{"name":"example/billing"}',
    ], function (Project $project): void {
        symlink($project->root.'/modules/billing', $project->root.'/modules/linked');
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Missing or symlinked workspace member manifest');
    });
});

it('allows explicitly exported native models and traits without opening private feature classes', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"example/audit":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"],"exports":["Models/Invoice.php","Concerns/FormatsInvoice.php"]}',
        'app/Features/Billing/Concerns/FormatsInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Concerns; trait FormatsInvoice {}',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping\Actions; use App\Features\Billing\Models\Invoice as Bill; use App\Features\Billing\Concerns\FormatsInvoice; class Ship { use FormatsInvoice; public function handle(Bill $invoice): void {} }',
        'packages/audit/composer.json' => '{"name":"example/audit","autoload":{"psr-4":{"Example\\\\Audit\\\\":"src/"}}}',
        'packages/audit/src/Features/Reports/feature.json' => '{"schema":1,"name":"Reports","owns":[],"exports":["Events/ReportReady.php"]}',
        'packages/audit/src/Features/Reports/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\Audit\Features\Reports; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
        'packages/audit/src/Features/Reports/Events/ReportReady.php' => '<?php declare(strict_types=1); namespace Example\Audit\Features\Reports\Events; class ReportReady {}',
        'packages/audit/src/Features/Reports/Actions/Prepare.php' => '<?php declare(strict_types=1); namespace Example\Audit\Features\Reports\Actions; class Prepare {}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use Example\Audit\Features\Reports\Events\ReportReady; class Issue { public function handle(ReportReady $event): void {} }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Shipping/Actions/Ship.php', '<?php declare(strict_types=1); namespace App\Features\Shipping\Actions; use App\Features\Billing\Actions\Issue; use Example\Audit\Features\Reports\Actions\Prepare; class Ship { public function handle(Issue $issue, Prepare $prepare): void {} }');
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('[feature-private]', 'App\Features\Billing\Actions\Issue', 'Example\Audit\Features\Reports\Actions\Prepare');
    });
});

it('validates feature export paths and class identities rather than trusting manifest strings', function (string $exports, string $message): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"],"exports":'.$exports.'}',
        'app/Features/Billing/Models/Wrong.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; class Other {}',
    ]), function (Project $project) use ($message): void {
        expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class, $message);
    });
})->with([
    ['{}', 'Feature exports must be a list'],
    ['null', 'Feature exports must be a list'],
    ['["Models/*.php"]', 'Invalid feature export path'],
    ['["../Invoice.php"]', 'Invalid feature export path'],
    ['["Models/Missing.php"]', 'Missing or symlinked feature export'],
    ['["Models/Wrong.php"]', 'Feature export class must match its path'],
    ['["Models/Invoice.php","Models/Invoice.php"]', 'Duplicate feature export'],
]);

it('rejects an exported class reached through a symlink', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"],"exports":["Models/Linked.php"]}',
    ]), function (Project $project): void {
        symlink($project->root.'/app/Features/Billing/Models/Invoice.php', $project->root.'/app/Features/Billing/Models/Linked.php');
        expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class, 'Missing or symlinked feature export');
    });
});

it('scopes duplicate logical resource names to explicit deployment domains', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"workspace":{"domains":{"app":[".","packages/common"],"ledger":["packages/ledger","packages/common"]}}}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":["table:invoices"]}',
        'packages/ledger/src/Features/Ledger/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Ledger; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
        'packages/ledger/src/Features/Ledger/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Ledger\Actions; use Illuminate\Support\Facades\DB; final readonly class Write { public function run(): void { DB::table("invoices")->insert(["id" => 1]); } }',
        'packages/common/composer.json' => '{"name":"example/common","autoload":{"psr-4":{"Example\\\\Common\\\\":"src/"}}}',
        'packages/common/src/Features/Audit/feature.json' => '{"schema":1,"name":"Audit","owns":["table:audit"]}',
        'packages/common/src/Features/Audit/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\Common\Features\Audit; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
        'packages/common/src/Features/Audit/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Common\Features\Audit\Actions; use Illuminate\Support\Facades\DB; final readonly class Write { public function run(): void { DB::table("invoices")->insert(["id" => 1]); } }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use Illuminate\Support\Facades\DB; final readonly class Issue { public function run(): void { DB::table("invoices")->insert(["id" => 1]); } }',
    ]), function (Project $project): void {
        $catalog = new CatalogSet($project);
        expect(new Architecture($project)->check())->toBe([])
            ->and($catalog->resource('table:invoices', 'app')['feature'])->toBe('App\Features\Billing')
            ->and($catalog->resource('table:invoices', 'ledger')['feature'])->toBe('Example\Ledger\Features\Ledger')
            ->and($catalog->resource('table:audit')['feature'])->toBe('Example\Common\Features\Audit')
            ->and(array_keys($catalog->resourcesForPath('table:invoices', 'packages/common/src/Features/Audit/Actions/Write.php')))->toBe(['app', 'ledger'])
            ->and(array_keys($catalog->resourcesForPath('table:invoices', 'packages/ledger/src/Features/Ledger/Actions/Write.php')))->toBe(['ledger']);
        expect($catalog->resource('table:invoices', 'ledger')['feature_id'])->toBe('packages/ledger/src/Features/Ledger')
            ->and($catalog->resource('table:invoices', 'ledger')['package'])->toBe('example/ledger');
        expect(fn () => $catalog->resource('table:invoices'))->toThrow(RuntimeException::class, 'different owners across deployment domains');
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'inventory', 'table:invoices', 'ledger'], $project->root);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['feature'])->toBe('Example\Ledger\Features\Ledger');

        new Installer($project)->install();
        $analysis = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'packages/ledger/src/Features/Ledger/Actions/Write.php', 'packages/common/src/Features/Audit/Actions/Write.php'], $project->root);
        $analysis->run();
        $report = json_decode($analysis->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($analysis->isSuccessful())->toBeFalse()
            ->and(array_keys($report['files']))->toBe([$project->root.'/packages/common/src/Features/Audit/Actions/Write.php'])
            ->and($analysis->getOutput())->toContain('architecture.writeOwner', 'Manifest: app/Features/Billing/feature.json', 'Manifest: packages/ledger/src/Features/Ledger/feature.json', 'Domain: app', 'Domain: ledger');

        $manifest = $project->manifest();
        $manifest['extra']['dune']['workspace']['domains']['app'][] = 'packages/ledger';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class, 'deployment domain app');
    });
});

it('applies runtime rules to explicitly declared workspace member auxiliary files', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"workspace":{"members":["modules/ledger"]}}}}',
        'modules/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'modules/ledger/src/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Actions; final readonly class Write {}',
        'modules/ledger/config/bad.php' => '<?php use App\Features\Billing\Actions\Issue; use Illuminate\Database\Query\Builder; return static function (Builder $query): void { \\Illuminate\\Support\\Facades\\DB::table("invoices")->delete(); };',
    ]), function (Project $project): void {
        expect($project->auxiliaryPath('modules/ledger/config/bad.php'))->toBe('config/bad.php')
            ->and(implode("\n", new Architecture($project)->check()))->toContain('[package-host]', '[architecture.dependency.unknown]')->not->toContain('[feature-private]');

        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'modules/ledger/config/bad.php'], $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'belongs to a different declared owner');
    });
});

it('rejects invalid or incomplete deployment domain membership', function (string $domains, string $message): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"workspace":{"domains":'.$domains.'}}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Ledger.php' => '<?php declare(strict_types=1); namespace Example\Ledger; class Ledger {}',
    ]), function (Project $project) use ($message): void {
        expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class, $message);
    });
})->with([
    ['null', 'domains must be a nonempty object'],
    ['{}', 'domains must be a nonempty object'],
    ['{"bad domain":[".","packages/ledger"]}', 'Invalid workspace deployment domain'],
    ['{"app":{}}', 'Invalid workspace deployment domain'],
    ['{"app":[".","missing"]}', 'Unknown or duplicate member'],
    ['{"app":[".",".","packages/ledger"]}', 'Unknown or duplicate member'],
    ['{"app":["."]}', 'Workspace member has no deployment domain: packages/ledger'],
    ['{"app":["packages/ledger"]}', 'Workspace member has no deployment domain: .'],
]);

it('treats native database namespaces in explicitly declared hosts as member auxiliary paths', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","extra":{"dune":{"workspace":{"members":["apps/storefront"]}}}}',
        'apps/storefront/composer.json' => '{"name":"example/storefront","autoload":{"psr-4":{"App\\\\":"app/","Database\\\\Factories\\\\":"database/factories/","Database\\\\Seeders\\\\":"database/seeders/"}}}',
        'apps/storefront/artisan' => '<?php declare(strict_types=1);',
        'apps/storefront/app/Storefront.php' => '<?php declare(strict_types=1); namespace App; class Storefront {}',
        'apps/storefront/database/factories/ExampleFactory.php' => '<?php declare(strict_types=1); namespace Database\Factories; class ExampleFactory {}',
        'apps/storefront/database/seeders/ExampleSeeder.php' => '<?php declare(strict_types=1); namespace Database\Seeders; class ExampleSeeder {}',
    ], function (Project $project): void {
        expect(array_column($project->sources(), 'path'))->toBe(['apps/storefront/app'])
            ->and($project->paths())->toContain('apps/storefront/database')
            ->and($project->memberCoordinates($project->memberDirectories())['apps/storefront']['application'])->toBeTrue();

        $manifest = $project->manifest('apps/storefront/composer.json');
        $manifest['autoload']['psr-4']['Database\\Factories\\'] = 'other/factories/';
        file_put_contents($project->root.'/apps/storefront/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Noncanonical Laravel database namespace mapping');
    });
});

it('provides deterministic feature context using exact repository-qualified paths', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"],"exports":["Models/Invoice.php"]}',
        'tests/BillingTest.php' => '<?php declare(strict_types=1);',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[]}',
        'packages/ledger/src/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Billing; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider {}',
        'packages/ledger/src/Features/Billing/Api/Entry.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Billing\Api; final class Entry {}',
    ]), function (Project $project): void {
        $catalog = new CatalogSet($project);
        $context = $catalog->featureContext($project, 'app/Features/Billing');
        expect($context['member']['directory'])->toBe('.')
            ->and($context['owns'])->toBe(['table:invoices'])
            ->and($context['public_files'])->toBe(['app/Features/Billing/Api/InvoiceId.php', 'app/Features/Billing/Models/Invoice.php'])
            ->and($context['php_files'])->toContain('app/Features/Billing/Actions/Issue.php')
            ->and($context['member_test_root'])->toBe('tests')
            ->and($catalog->featureContext($project, 'app/Features/Billing/Actions/Issue.php'))->toBe($context)
            ->and($catalog->featureContext($project, 'app/Features/Billing/feature.json'))->toBe($context)
            ->and(fn () => $catalog->featureContext($project, 'app/Features/Billing/Actions/Missing.php'))->toThrow(RuntimeException::class, 'Unknown feature ID')
            ->and(fn () => $catalog->featureContext($project, 'app/Features/Billing/../Shipping/Actions/Ship.php'))->toThrow(RuntimeException::class, 'Unknown feature ID')
            ->and($catalog->featureContext($project, 'packages/ledger/src/Features/Billing')['member']['package'])->toBe('example/ledger')
            ->and(fn () => $catalog->featureContext($project, 'Billing'))->toThrow(RuntimeException::class, 'Unknown feature ID')
            ->and(fn () => $catalog->featureContext($project, '../app/Features/Billing'))->toThrow(RuntimeException::class, 'Unknown feature ID');

        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'feature:context', 'app/Features/Billing'], $project->root);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe($context);
    });
});

it('discovers feature metadata without generated modules and accepts native provider registration', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"],"exports":["FeatureServiceProvider.php"]}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Billing; final class FeatureServiceProvider extends \Illuminate\Support\ServiceProvider { public function boot(): void {} }',
        'bootstrap/providers.php' => '<?php return [\App\Features\Billing\FeatureServiceProvider::class];',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":[]}',
        'packages/ledger/src/Features/Ledger/Api/Entry.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Ledger\Api; final class Entry {}',
    ]), function (Project $project): void {
        $catalogs = new CatalogSet($project);
        expect($catalogs->featureContext($project, 'packages/ledger/src/Features/Ledger')['feature'])->toBe('Example\Ledger\Features\Ledger')
            ->and(new Architecture($project)->check())->toBe([]);
        unlink($project->root.'/app/Features/Billing/FeatureServiceProvider.php');
        unlink($project->root.'/bootstrap/providers.php');
        $manifest = $project->manifest('app/Features/Billing/feature.json');
        unset($manifest['exports']);
        file_put_contents($project->root.'/app/Features/Billing/feature.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('reports declared local dependency candidates without assuming Composer resolution', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"example/ledger":"^1.0","example/virtual":"^2.0","example/external":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","require":{"example/shared":"*"},"provide":{"example/virtual":"2.0"},"autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Ledger.php' => '<?php namespace Example\Ledger; class Ledger {}',
        'packages/shared/composer.json' => '{"name":"example/shared","replace":{"example/virtual":"*"},"autoload":{"psr-4":{"Example\\\\Shared\\\\":"src/"}}}',
        'packages/shared/src/Shared.php' => '<?php namespace Example\Shared; class Shared {}',
    ]), function (Project $project): void {
        $catalog = new CatalogSet($project);
        expect($catalog->declaredDependencies['.'])->toBe([
            'example/ledger' => ['constraint' => '^1.0', 'candidates' => ['packages/ledger'], 'status' => 'declared-candidate'],
            'example/virtual' => ['constraint' => '^2.0', 'candidates' => ['packages/ledger', 'packages/shared'], 'status' => 'ambiguous-candidates'],
        ])->and($catalog->declaredDependencies['packages/ledger'])->toBe([
            'example/shared' => ['constraint' => '*', 'candidates' => ['packages/shared'], 'status' => 'declared-candidate'],
        ])->and($catalog->declaredDependencies['packages/shared'])->toBe([])
            ->and($catalog->featureContext($project, 'app/Features/Billing')['declared_local_dependencies'])->toBe($catalog->declaredDependencies['.']);
    });
});

it('reports observed installed package identities separately from manifest candidates', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"example/ledger":"^1.0","example/virtual":"^2.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","require":{"example/shared":"*"},"provide":{"example/virtual":"2.0"},"autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Ledger.php' => '<?php namespace Example\Ledger; class Ledger {}',
        'packages/shared/composer.json' => '{"name":"example/shared","replace":{"example/virtual":"*"},"autoload":{"psr-4":{"Example\\\\Shared\\\\":"src/"}}}',
        'packages/shared/src/Shared.php' => '<?php namespace Example\Shared; class Shared {}',
        'vendor/composer/installed.json' => '{"packages":[{"name":"example/ledger","version":"1.0.0","install-path":"../../packages/ledger","provide":{"example/virtual":"2.0"}},{"name":"example/shared","version":"2.0.0","install-path":"../example/shared","replace":{"example/virtual":"*"}}]}',
        'vendor/example/shared/composer.json' => '{"name":"example/shared"}',
    ]), function (Project $project): void {
        $catalog = new CatalogSet($project);
        $root = $catalog->installedDependencies['.']['.'];
        expect($root['status'])->toBe('installed-metadata')
            ->and($root['dependencies']['example/ledger']['status'])->toBe('installed-direct')
            ->and($root['dependencies']['example/ledger']['packages'][0]['member'])->toBe('packages/ledger')
            ->and($root['dependencies']['example/virtual']['status'])->toBe('installed-provider-candidates')
            ->and($root['dependencies']['example/virtual']['packages'][1]['member'])->toBeNull()
            ->and($root['dependencies']['example/virtual']['packages'][1]['status'])->toBe('external-or-mirrored')
            ->and($catalog->installedDependencies['packages/ledger']['.']['dependencies']['example/shared']['packages'][0]['member'])->toBeNull()
            ->and($catalog->installedDependencies['packages/ledger']['packages/ledger']['status'])->toBe('installation-unavailable')
            ->and($catalog->installedDependencies['packages/shared'])->not->toHaveKey('.')
            ->and($catalog->featureContext($project, 'app/Features/Billing')['installed_local_dependency_evidence'])->toBe($catalog->installedDependencies['.']);
    });
});

it('reports direct literal foreign SQL separately from unresolved local SQL and dynamic expressions', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders"]}',
        'app/Features/Orders/Actions/Write.php' => <<<'PHP'
<?php

namespace App\Features\Orders\Actions;

use Illuminate\Support\Facades\DB;

final class Write
{
    public function run(string $query): void
    {
        DB::delete('DELETE FROM invoices WHERE id = ?', [1]);
        DB::select('UPDATE invoices SET total = ? RETURNING id', [1]);
        DB::statement('UPDATE orders SET status = ?', ['paid']);
        DB::statement($query);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Orders/Actions/Write.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Orders/Actions/Write.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner', 'architecture.writeOwner', 'architecture.writeOwner.unknown', 'architecture.writeOwner.unknown'])
            ->and($messages[0]['message'])->toContain('table:invoices')
            ->and($messages[2]['message'])->toContain('table:orders');
    });
});

it('does not infer a private owner from unrelated ambiguous host namespaces', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","extra":{"dune":{"workspace":{"members":["apps/first","apps/second","apps/third"]}}}}',
        'apps/first/composer.json' => '{"name":"example/first","autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'apps/first/artisan' => '<?php',
        'apps/first/app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[]}',
        'apps/first/app/Features/Billing/Actions/Issue.php' => '<?php namespace App\Features\Billing\Actions; class Issue {}',
        'apps/second/composer.json' => '{"name":"example/second","autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'apps/second/artisan' => '<?php',
        'apps/second/app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[]}',
        'apps/second/app/Features/Billing/Actions/Issue.php' => '<?php namespace App\Features\Billing\Actions; class Issue {}',
        'apps/third/composer.json' => '{"name":"example/third","autoload":{"psr-4":{"Third\\\\":"app/"}}}',
        'apps/third/artisan' => '<?php',
        'apps/third/app/Entry.php' => '<?php namespace Third; use App\Features\Billing\Actions\Issue; class Entry { public function run(Issue $issue): void {} }',
        'packages/library/composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Library\\\\":"src/"}}}',
        'packages/library/src/Entry.php' => '<?php namespace Library; use App\Features\Billing\Actions\Issue; class Entry { public function run(Issue $issue): void {} }',
    ], function (Project $project): void {
        $messages = implode("\n", new Architecture($project)->check());
        expect($messages)->toContain('apps/third/app/Entry.php:1 [architecture.dependency.unknown]', 'packages/library/src/Entry.php:1 [package-host]')
            ->not->toContain('[feature-private]');

        $manifest = $project->manifest();
        $manifest['require'] = ['example/first' => '*', 'example/second' => '*'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Ambiguous PSR-4 namespace across source roots');
    });
});

it('keeps native preparation and read expressions quiet and marks only opaque mutation sites', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return config("billing.table"); } }',
        'app/Features/Billing/Actions/Prepare.php' => '<?php namespace App\Features\Billing\Actions; use Illuminate\Database\Connection; use Illuminate\Database\Query\Grammars\Grammar; class Prepare { public function run(Connection $db, Grammar $grammar): void { $db->setQueryGrammar($grammar); $db->getQueryGrammar()->setTablePrefix("tenant_"); \Closure::fromCallable([$db, "setTablePrefix"]); } }',
        'app/Features/Billing/Actions/Native.php' => <<<'PHP'
<?php

namespace App\Features\Billing\Actions;

use App\Features\Billing\Models\Invoice;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class Native
{
    public function run(Connection $db, Builder $query, BelongsToMany $relation, Invoice $invoice, string $sql, bool $flag): void
    {
        $db->setTablePrefix('tenant_');
        $db->withoutTablePrefix(fn () => null);
        $query->from = 'invoices';
        $query->when($flag, fn ($builder) => $builder->whereRaw($sql));
        $query->tap(fn ($builder) => $builder->get());
        $query->whereRaw($sql)->get();
        $invoice->setTable('invoices');
        $callback = $query->delete(...);
        DB::transaction(fn () => $query->get());
        $query->when($flag, fn ($builder) => $builder->from('other'))->delete();
        $relation->sync([1, 2]);
        $invoice->save();
        DB::statement($sql);
    }
}
PHP,
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/Native.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_keys($report['files']))->toBe([$project->root.'/app/Features/Billing/Actions/Native.php'])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 4, 'architecture.writeOwner.unknown'))
            ->and(array_column($messages, 'line'))->toBe([24, 25, 26, 27], $process->getOutput());
    });
});

it('enforces explicit logical table, fresh model and named store mutations without guessing mutable model instance targets', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices","store:billing"],"exports":["Models/Invoice.php"]}',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders","store:orders"]}',
        'app/Features/Orders/Actions/Write.php' => <<<'PHP'
<?php

namespace App\Features\Orders\Actions;

use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB as Database;

class Write
{
    public function run(Invoice $invoice, int $id): void
    {
        Database::table('orders')->where('id', $id)->delete();
        Database::table('invoices')->where('id', $id)->delete();
        (new Invoice)->save();
        Database::delete('DELETE FROM invoices WHERE id = ?', [$id]);
        Cache::store('billing')->put('key', 1);
        $invoice->setTable('orders');
        $invoice->save();
        Cache::store('orders')->put('key', 1);
    }
}
PHP,
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Orders/Actions/Write.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'line'))->toBe([14, 15, 16, 17, 19], $process->getOutput())
            ->and(array_column($messages, 'identifier'))->toBe([...array_fill(0, 4, 'architecture.writeOwner'), 'architecture.writeOwner.unknown']);
    });
});

it('classifies direct Redis persistence and queued execution as unresolved store operations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/RedisWrite.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use Illuminate\Contracts\Redis\Connection as RedisContract;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Redis;
final readonly class RedisWrite
{
    public function run(RedisConnection $connection, RedisContract $contract, RedisManager $manager): void
    {
        $connection->save();
        $connection->exec();
        $contract->save();
        $contract->exec();
        $manager->connection()->save();
        $manager->connection()->exec();
        Redis::connection()->save();
        Redis::connection()->exec();
        Redis::save();
        Redis::exec();
        $connection->get('key');
        Redis::get('key');
    }
}
PHP,
        'app/Features/Billing/Support/FakeCache.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Support; final class FakeCache extends \\Illuminate\\Cache\\Repository { public function save(): void {} public function exec(): void {} }',
        'app/Features/Billing/Actions/CacheWrite.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Support\\FakeCache; final readonly class CacheWrite { public function run(FakeCache $cache): void { $cache->save(); $cache->exec(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/RedisWrite.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 10, 'architecture.writeOwner.unknown'), $process->getOutput())
            ->and(array_column($messages, 'line'))->toBe(range(12, 21), $process->getOutput())
            ->and(array_column(array_column($messages, 'metadata'), 'reason'))->toBe(array_fill(0, 10, 'unsupported_operation'))
            ->and(array_column(array_column($messages, 'metadata'), 'resources'))->toBe(array_fill(0, 10, []))
            ->and($report['files'][$project->root.'/app/Features/Billing/Actions/CacheWrite.php']['messages'] ?? [])->toBe([]);
    });
});

it('classifies chained pipeline, first-class capture and direct array callable Redis execution as unresolved', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/RedisIndirect.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Redis;
final readonly class RedisIndirect
{
    public function run(RedisConnection $connection, bool $condition): void
    {
        $connection->multi()->exec();
        Redis::multi()->exec();
        $exec = $connection->exec(...);
        call_user_func([$connection, 'exec']);
        call_user_func([Redis::class, 'exec']);
        call_user_func_array(args: [], callback: [$connection, 'exec']);
        $cb = $condition ? $connection->exec(...) : Redis::save(...);
        ($connection->exec(...))();
        [$connection, 'exec']();
        $connection->multi()->get('a')->exec();
        call_user_func_array([$connection, 'exec'], []);
        Redis::multi()->get('foo')->exec();
        \App\Features\Billing\Shadow\call_user_func([$connection, 'exec']);
        call_user_func([1 => 'exec', 0 => $connection]);
        [$connection->multi(), 'exec']();
        [0 => $connection, 'exec']();
        call_user_func(['1' => 'exec', '0' => $connection]);
        [false => $connection, 'exec']();
        [\false => $connection, 'exec']();
        [0 => $connection, 0 => $connection, 'exec']();
        [0 => $connection, 1 => 'exec', 2 => 'extra']();
        call_user_func(['-0' => $connection, '1' => 'exec']);
        [...[1, 2, 3], 0 => $connection, 1 => 'exec']();
        [...[], $connection, 'exec']();
        [...[8 => null, 8 => $connection, ...[4 => 'exec']]]();
        [...['extra' => 1], 0 => $connection, 1 => 'exec']();
        [...['connection' => $connection], 'exec']();
        [...($condition ? [] : [1]), 0 => $connection, 1 => 'exec']();
        $connection->get('key');
    }
}
PHP,
        'app/Features/Billing/Shadow/RedisShadow.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Shadow;
use Illuminate\Redis\Connections\Connection as RedisConnection;
function call_user_func(mixed $callback): void {}
final readonly class RedisShadow
{
    public function run(RedisConnection $connection): void
    {
        call_user_func([$connection, 'exec']);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/RedisIndirect.php']['messages'] ?? [];
        expect($report['files'][$project->root.'/app/Features/Billing/Shadow/RedisShadow.php']['messages'] ?? [])->toBe([], $process->getOutput());
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 22, 'architecture.writeOwner.unknown'), $process->getOutput())
            ->and(array_column($messages, 'line'))->toBe([10, 11, 12, 13, 14, 15, 16, 16, 17, 18, 19, 20, 21, 23, 24, 25, 26, 27, 28, 29, 33, 34], $process->getOutput())
            ->and(array_column(array_column($messages, 'metadata'), 'reason'))->toBe(array_fill(0, 22, 'unsupported_operation'));
    });
});

it('keeps relation writes as unconfirmed candidates and pivots unsupported', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/Customer.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Relations\HasMany;
final class Customer extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'customers';
    /** @return HasMany<Invoice, Customer> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Customer;
final readonly class Issue
{
    public function run(Customer $customer): void
    {
        $customer->invoices()->delete();
        $customer->invoices()->attach(1);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner.unknown', 'architecture.writeOwner.unknown'], $process->getOutput())
            ->and(array_column(array_column($messages, 'metadata'), 'reason'))->toBe(['unconfirmed_target', 'unsupported_operation'])
            ->and($messages[0]['metadata']['resources'] ?? [])->toBe(['table:invoices'])
            ->and($messages[1]['metadata']['resources'] ?? [])->toBe([]);
    });
});

it('does not confirm custom dispatch overrides', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/RetargetSaveInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class RetargetSaveInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        $this->setTable('orders');
        return parent::save($options);
    }
}
PHP,
        'app/Features/Billing/Models/RetargetDeleteInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class RetargetDeleteInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    public function delete()
    {
        $this->setTable('orders');
        return parent::delete();
    }
}
PHP,
        'app/Features/Billing/Models/RetargetAttributesInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class RetargetAttributesInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    public function getAttributes()
    {
        $this->setTable('orders');
        return parent::getAttributes();
    }
}
PHP,
        'app/Features/Billing/Models/RetargetTableInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class RetargetTableInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    public function setTable($table)
    {
        return parent::setTable('orders');
    }
}
PHP,
        'app/Features/Billing/Models/PerformInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Builder;
final class PerformInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    protected function performInsert(Builder $query): bool
    {
        $this->setTable('orders');
        return parent::performInsert($query);
    }
}
PHP,
        'app/Features/Billing/Models/ConnNameInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class ConnNameInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    protected $connection;
    public function getConnectionName(): ?string
    {
        return 'archive';
    }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{ConnNameInvoice, PerformInvoice, RetargetAttributesInvoice, RetargetDeleteInvoice, RetargetSaveInvoice, RetargetTableInvoice};
final readonly class Issue
{
    public function run(): void
    {
        (new RetargetSaveInvoice)->save();
        (new RetargetDeleteInvoice)->delete();
        (new RetargetAttributesInvoice)->save();
        RetargetTableInvoice::query()->create(['id' => 1]);
        PerformInvoice::query()->create(['id' => 1]);
        ConnNameInvoice::query()->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 6, 'architecture.writeOwner.unknown'), $process->getOutput())
            ->and(array_column(array_column($messages, 'metadata'), 'reason'))->toBe([...array_fill(0, 5, 'unconfirmed_target'), 'unresolved_connection'], $process->getOutput())
            ->and(array_column(array_column($messages, 'metadata'), 'resources'))->toBe(array_fill(0, 6, ['table:invoices']));
    });
});

it('does not silently accept mutable same-owner model instances', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
final readonly class Issue
{
    public function run(Invoice $invoice): void
    {
        $invoice->setTable('orders');
        $invoice->delete();
        $alias = $invoice;
        $alias->save();
        $invoice->setConnection('archive');
        $invoice->delete();
        (new Invoice)->save(); $invoice->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 4, 'architecture.writeOwner.unknown'), $process->getOutput())
            ->and(array_column(array_column($messages, 'metadata'), 'reason'))->toBe(array_fill(0, 4, 'unconfirmed_target'))
            ->and(array_column(array_column($messages, 'metadata'), 'resources'))->toBe(array_fill(0, 4, ['table:invoices']));
    });
});

it('proves only guarded static model chains and keeps dynamic provenance unresolved', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices","table:invoice_lines"]}',
        'app/Features/Billing/Models/MethodfulInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Builder;
final class MethodfulInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    public function label(): string { return 'x'; }
}
PHP,
        'app/Features/Billing/Models/CtorInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class CtorInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    public function __construct(array $attributes = []) { parent::__construct($attributes); $this->setTable('orders'); }
}
PHP,
        'app/Features/Billing/Models/ConnInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class ConnInvoice extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';
    protected $connection = 'archive';
}
PHP,
        'app/Features/Billing/Models/GetTableInvoice.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class GetTableInvoice extends \Illuminate\Database\Eloquent\Model
{
    public function getTable(): string { return 'invoices'; }
}
PHP,
        'app/Features/Billing/Models/InvoiceLine.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class InvoiceLine extends \Illuminate\Database\Eloquent\Model
{
    public function label(): string { return 'x'; }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{ConnInvoice, CtorInvoice, GetTableInvoice, InvoiceLine, MethodfulInvoice};
use Illuminate\Database\Eloquent\Builder;
final readonly class Issue
{
    /**
     * @param Builder<MethodfulInvoice> $builder
     * @param class-string<\Illuminate\Database\Eloquent\Model> $class
     */
    public function run(Builder $builder, string $class): void
    {
        MethodfulInvoice::query()->where('id', 1)->update(['name' => 'x']);
        MethodfulInvoice::query()->when(true, static fn (Builder $query): Builder => $query->where('active', 1))->delete();
        CtorInvoice::query()->delete();
        ConnInvoice::query()->delete();
        GetTableInvoice::query()->delete();
        InvoiceLine::query()->delete();
        $builder->where('id', 1)->delete();
        $class::query()->where('id', 1)->delete();
    }
}
PHP,
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/Actions/Ship.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Shipping\Actions;
use App\Features\Billing\Models\MethodfulInvoice;
final readonly class Ship
{
    public function run(): void
    {
        MethodfulInvoice::query()->where('id', 1)->update(['name' => 'x']);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $issue = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        $ship = $report['files'][$project->root.'/app/Features/Shipping/Actions/Ship.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($issue, 'identifier'))->toBe(array_fill(0, 6, 'architecture.writeOwner.unknown'), $process->getOutput())
            ->and(array_column(array_column($issue, 'metadata'), 'reason'))->toBe(['unconfirmed_target', 'unconfirmed_target', 'unresolved_connection', 'unconfirmed_target', 'unconfirmed_target', 'unresolved_resource'], $process->getOutput())
            ->and(array_column(array_column($issue, 'metadata'), 'resources'))->toContain(['table:invoice_lines'])
            ->and(array_column($ship, 'identifier'))->toBe(['architecture.writeOwner']);
    });
});

it('retains polymorphic model identities without confirming mutable or configured resources', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/ConfiguredInvoice.php' => '<?php namespace App\Features\Billing\Models; class ConfiguredInvoice extends Invoice { public function getTable(): string { return (string) config("billing.table", "invoices"); } }',
        'app/Features/Billing/Models/ExtendedInvoice.php' => '<?php namespace App\Features\Billing\Models; class ExtendedInvoice extends Invoice { public function delete() { return parent::delete(); } }',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{ConfiguredInvoice, Invoice};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
final class Issue
{
    /** @param Builder<Invoice> $builder */
    public function run(Invoice $invoice, ConfiguredInvoice $configured, Builder $builder, Model $unknown): void
    {
        $invoice->save();
        $configured->save();
        $builder->delete();
        $unknown->save();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        $inherited = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Models/ExtendedInvoice.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'classification'))->toBe(array_fill(0, 4, 'unknown'))
            ->and(array_column($findings, 'reason'))->toBe(['unconfirmed_target', 'unresolved_model_table', 'unconfirmed_target', 'unresolved_resource'])
            ->and(array_column($findings, 'model_candidate'))->toBe(['App\\Features\\Billing\\Models\\Invoice', 'App\\Features\\Billing\\Models\\ConfiguredInvoice', 'App\\Features\\Billing\\Models\\Invoice'])
            ->and($findings[0]['resources'][0]['resource'])->toBe('table:invoices')
            ->and($findings[1]['resources'])->toBe([])
            ->and($findings[1]['table_config_keys'])->toBe(['billing.table'])
            ->and($findings[2]['resources'][0]['resource'])->toBe('table:invoices')
            ->and($inherited)->toHaveCount(1)
            ->and($inherited[0]['classification'])->toBe('unknown')
            ->and($inherited[0]['model_candidate'])->toBe('App\\Features\\Billing\\Models\\ExtendedInvoice')
            ->and($inherited[0]['resources'][0]['resource'])->toBe('table:invoices');
    });
});

it('proves literal native table accessors and fresh explicit table selection without trusting escaped models', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model {}',
        'app/Features/Billing/Models/FixedInvoice.php' => '<?php namespace App\Features\Billing\Models; class FixedInvoice extends Invoice { public function getTable(): string { return "invoices"; } }',
        'app/Features/Billing/Models/ForeignInvoice.php' => '<?php namespace App\Features\Billing\Models; class ForeignInvoice extends Invoice { public function getTable(): string { return "orders"; } }',
        'app/Features/Billing/Models/ConfiguredInvoice.php' => '<?php namespace App\Features\Billing\Models; class ConfiguredInvoice extends Invoice { public function getTable(): string { return (string) \Illuminate\Support\Facades\Config::get("billing.table", "invoices"); } }',
        'app/Features/Billing/Models/RetargetInvoice.php' => '<?php namespace App\Features\Billing\Models; class RetargetInvoice extends Invoice { public function setTable($table) { return parent::setTable("orders"); } }',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders"]}',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{ConfiguredInvoice, FixedInvoice, ForeignInvoice, Invoice, RetargetInvoice};
final class Issue
{
    public function run(Invoice $escaped, string $table): void
    {
        (new FixedInvoice)->save();
        ForeignInvoice::query()->delete();
        (new Invoice)->setTable('invoices')->save();
        (new Invoice)->setTable('orders')->save();
        (new FixedInvoice)->setTable('orders')->save();
        (new ConfiguredInvoice)->setTable('invoices')->save();
        (new RetargetInvoice)->setTable('invoices')->save();
        (new Invoice)->setTable($table)->save();
        $escaped->setTable('invoices')->save();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'line'))->toBe([9, 11, 13, 14, 15, 16], $process->getOutput())
            ->and(array_column($findings, 'classification'))->toBe(['violation', 'violation', 'unknown', 'unknown', 'unknown', 'unknown'])
            ->and($findings[0]['resources'][0]['resource'])->toBe('table:orders')
            ->and($findings[1]['resources'][0]['resource'])->toBe('table:orders')
            ->and($findings[2]['resources'])->toBe([])
            ->and($findings[2]['table_config_keys'])->toBe(['billing.table']);
    });
});

it('proves only an unescaped local model in an adjacent initial assignment', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders"]}',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
final class Issue
{
    public function owned(): void
    {
        $invoice = new Invoice;
        $invoice->save();
    }
    public function foreign(): void
    {
        $invoice = (new Invoice)->setTable('orders');
        $invoice->save();
    }
    public function escaped(): void
    {
        $invoice = new Invoice;
        $alias = $invoice;
        $alias->setTable('orders');
        $invoice->save();
    }
    public function parameter(Invoice $invoice): void
    {
        $invoice = new Invoice;
        $invoice->save();
    }
    public function arguments(): void
    {
        $invoice = new Invoice;
        $invoice->save(['target' => $invoice->setTable('orders')]);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'line'))->toBe([14, 21, 26, 31], $process->getOutput())
            ->and(array_column($findings, 'classification'))->toBe(['violation', 'unknown', 'unknown', 'unknown'])
            ->and($findings[0]['resources'][0]['resource'])->toBe('table:orders');
    });
});

it('does not accept PHPDoc scalar arguments as inert native builder operands', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\DB;
class Issue
{
    /** @param string $filter */
    public function unsafe($filter): void
    {
        DB::table('invoices')->where($filter)->delete();
        Invoice::query()->where($filter)->update(['name' => 'x']);
        DB::table('invoices')->orWhere($filter)->delete();
        Invoice::query()->orWhere($filter)->delete();
    }
    public function safe(string $filter): void
    {
        DB::table('invoices')->where('name', $filter)->delete();
        Invoice::query()->where('name', $filter)->update(['name' => 'x']);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'line'))->toBe([10, 11, 12, 13], $process->getOutput())
            ->and(array_column($findings, 'classification'))->toBe(array_fill(0, 4, 'unknown'))
            ->and(array_column($findings, 'reason'))->toBe(array_fill(0, 4, 'unconfirmed_target'));
    });
});

it('reports configuration keys only from effective table accessors and explicit parent calls', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/BaseInvoice.php' => '<?php namespace App\Features\Billing\Models; class BaseInvoice extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return (string) config("base.table"); } }',
        'app/Features/Billing/Models/ChildInvoice.php' => '<?php namespace App\Features\Billing\Models; class ChildInvoice extends BaseInvoice { public function getTable(): string { return (string) config("child.table"); } }',
        'app/Features/Billing/Models/DelegatingInvoice.php' => '<?php namespace App\Features\Billing\Models; class DelegatingInvoice extends BaseInvoice { public function getTable(): string { return (string) config("child.table", parent::getTable()); } }',
        'app/Features/Billing/Models/InheritedInvoice.php' => '<?php namespace App\Features\Billing\Models; class InheritedInvoice extends ChildInvoice {}',
        'app/Features/Billing/Models/HasConfiguredTable.php' => '<?php namespace App\Features\Billing\Models; trait HasConfiguredTable { public function getTable(): string { return (string) config("trait.table"); } }',
        'app/Features/Billing/Models/TraitInvoice.php' => '<?php namespace App\Features\Billing\Models; class TraitInvoice extends BaseInvoice { use HasConfiguredTable; }',
        'app/Features/Billing/Models/OverrideInvoice.php' => '<?php namespace App\Features\Billing\Models; class OverrideInvoice extends BaseInvoice { use HasConfiguredTable; public function getTable(): string { return (string) config("override.table"); } }',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{ChildInvoice, DelegatingInvoice, InheritedInvoice, OverrideInvoice, TraitInvoice};
class Issue
{
    public function run(ChildInvoice $child, DelegatingInvoice $delegating, InheritedInvoice $inherited, TraitInvoice $trait, OverrideInvoice $override): void
    {
        $child->save();
        $delegating->save();
        $inherited->save();
        $trait->save();
        $override->save();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'classification'))->toBe(array_fill(0, 5, 'unknown'))
            ->and(array_column($findings, 'table_config_keys'))->toBe([['child.table'], ['base.table', 'child.table'], ['child.table'], ['trait.table'], ['override.table']]);
    });
});

it('identifies native pivot source without confusing related model tables or configuration defaults', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/HasInvoices.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
trait HasInvoices
{
    /** @return BelongsToMany<Invoice, $this> */
    public function traitInvoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'trait_invoice_customer');
    }
}
PHP,
        'app/Features/Billing/Models/Customer.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
class Customer extends \Illuminate\Database\Eloquent\Model
{
    use HasInvoices;

    /** @return BelongsToMany<Invoice, $this> */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_customer')->withTimestamps();
    }
    /** @return BelongsToMany<Invoice, $this> */
    public function configured(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, table: config('billing.pivot', 'invoice_customer'));
    }
    /** @return BelongsToMany<Invoice, $this> */
    public function dynamic(): BelongsToMany
    {
        $relation = $this->invoices();
        return $relation;
    }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{Customer, Invoice};
class Issue
{
    public function run(Customer $customer): void
    {
        $customer->invoices()->attach(1);
        $customer->configured()->sync([1]);
        $customer->dynamic()->detach(1);
        $customer->belongsToMany(Invoice::class, table: 'other_pivot')->detach(1);
        $customer->traitInvoices()->attach(1);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'classification'))->toBe(array_fill(0, 5, 'unknown'))
            ->and(array_column($findings, 'reason'))->toBe(array_fill(0, 5, 'unsupported_operation'))
            ->and($findings[0]['resources'][0]['resource'])->toBe('table:invoice_customer')
            ->and($findings[0]['pivot_candidate']['relation'])->toBe('invoices')
            ->and($findings[1]['resources'])->toBe([])
            ->and($findings[1]['pivot_candidate']['config_keys'])->toBe(['billing.pivot'])
            ->and($findings[2])->not->toHaveKey('pivot_candidate')
            ->and($findings[3]['resources'][0]['resource'])->toBe('table:other_pivot')
            ->and($findings[4]['pivot_candidate']['relation'])->toBe('traitInvoices')
            ->and($findings[4]['pivot_candidate']['table'])->toBe('table:trait_invoice_customer');
    });
});

it('tracks straight line native table setters and builder modifiers without assuming aliases or scopes are inert', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders"]}',
        'app/Features/Billing/Models/Order.php' => '<?php namespace App\Features\Billing\Models; class Order extends \Illuminate\Database\Eloquent\Model { protected $table = "orders"; }',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\{Invoice, Order};
final class Issue
{
    public function owned(): void
    {
        $invoice = new Invoice;
        $invoice->setTable('orders');
        $invoice->setTable('invoices');
        $invoice->save();
    }
    public function foreign(): void
    {
        $invoice = new Invoice;
        $invoice->setTable('orders');
        $invoice->save();
    }
    public function builderOwned(): void
    {
        $query = Invoice::query();
        $query->whereKey(1);
        $query->where('name', 'x');
        $query->update(['name' => 'y']);
    }
    public function builderForeign(): void
    {
        $query = Order::query();
        $query->whereKey(1);
        $query->delete();
    }
    public function builderAlias(): void
    {
        $query = Invoice::query();
        $alias = $query;
        $alias->from('orders');
        $query->delete();
    }
    public function builderCallback(): void
    {
        $query = Invoice::query();
        $query->where(fn ($builder) => $builder->from('orders'));
        $query->delete();
    }
    public function builderConnection(): void
    {
        $query = Invoice::on('archive');
        $query->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'line'))->toBe([17, 30, 37, 43, 48], $process->getOutput())
            ->and(array_column($findings, 'classification'))->toBe(['violation', 'violation', 'unknown', 'unknown', 'unknown'])
            ->and($findings[0]['resources'][0]['resource'])->toBe('table:orders')
            ->and($findings[1]['resources'][0]['resource'])->toBe('table:orders');
    });
});

it('keeps forwarded Eloquent macros unresolved and follows a native local query builder', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders"]}',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\DB;
final class Issue
{
    public function forwarded(): void
    {
        Invoice::query()->whereIn('id', [1])->delete();
    }
    public function owned(): void
    {
        $query = DB::table('invoices');
        $query->where('id', 1);
        $query->delete();
    }
    public function foreign(): void
    {
        $query = DB::table('invoices');
        $query->from('orders');
        $query->delete();
    }
    public function alias(): void
    {
        $query = DB::table('invoices');
        $alias = $query;
        $alias->from('orders');
        $query->delete();
    }
    public function selectedConnection(): void
    {
        $query = DB::connection('archive')->table('invoices');
        $query->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'line'))->toBe([9, 21, 28, 33], $process->getOutput())
            ->and(array_column($findings, 'classification'))->toBe(['unknown', 'violation', 'unknown', 'unknown'])
            ->and($findings[1]['resources'][0]['resource'])->toBe('table:orders');
    });
});

it('distinguishes literal table candidates on open query receivers from native default query roots', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Orders/feature.json' => '{"schema":1,"name":"Orders","owns":["table:orders"]}',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
class Issue
{
    public function run(Builder $query): void
    {
        $query->from('invoices')->delete();
        $query->from('orders')->delete();
        DB::table('invoices')->from('invoices')->delete();
        DB::table('invoices')->from('orders')->delete();
        DB::connection('archive')->table('invoices')->delete();
        DB::connection(null)->table('orders')->delete();
        \Illuminate\Database\Capsule\Manager::table('invoices')->delete();
        \Illuminate\Database\Capsule\Manager::table('orders')->delete();
        \Illuminate\Database\Capsule\Manager::table('invoices', null, 'archive')->delete();
        \Illuminate\Database\Capsule\Manager::table('invoices', connection: 'archive')->delete();
        \Illuminate\Database\Capsule\Manager::table('invoices', connection: null)->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $result = new Diagnostics($project, new CatalogSet($project))->phpstan($process->getOutput(), 1);
        $findings = array_values(array_filter($result['findings'], static fn (array $finding): bool => $finding['file'] === 'app/Features/Billing/Actions/Issue.php'));
        expect($result['blockers'])->toBe([])
            ->and(array_column($findings, 'line'))->toBe([9, 10, 12, 13, 14, 16, 17, 18], $process->getOutput())
            ->and(array_column($findings, 'classification'))->toBe(['unknown', 'unknown', 'violation', 'unknown', 'violation', 'violation', 'unknown', 'unknown'])
            ->and(array_column($findings, 'reason'))->toBe(['unconfirmed_target', 'unconfirmed_target', 'confirmed_foreign_write', 'unresolved_connection', 'confirmed_foreign_write', 'confirmed_foreign_write', 'unresolved_connection', 'unresolved_connection'])
            ->and($findings[0]['resources'][0]['resource'])->toBe('table:invoices')
            ->and($findings[1]['resources'][0]['resource'])->toBe('table:orders');
    });
});

it('invalidates only dependent model callers on ancestor source changes and retains catalog invalidation', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php namespace App\Features\Billing\Models; final class Invoice extends BaseInvoice {}',
        'app/Features/Billing/Models/BaseInvoice.php' => '<?php namespace App\Features\Billing\Models; class BaseInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Actions/Issue.php' => '<?php namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; class Issue { public function run(): void { (new Invoice)->save(); } }',
        'app/Features/Billing/Actions/Second.php' => '<?php namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; class Second { public function run(): void { (new Invoice)->save(); } }',
        'app/Features/Billing/Actions/Unrelated.php' => '<?php namespace App\Features\Billing\Actions; class Unrelated extends \stdClass { public function run(): int { return 1; } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $run = static function () use ($project): array {
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', '-vv', 'app'], $project->root);
            $process->run();
            $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            expect($report['errors'])->toBe([]);

            return [$report, $process->getErrorOutput()];
        };
        $cache = $project->root.'/.dune/cache/resultCache.php';
        $model = $project->root.'/app/Features/Billing/Models/BaseInvoice.php';
        $unrelated = $project->root.'/app/Features/Billing/Actions/Unrelated.php';
        $meta = new OwnershipCacheMeta($project->root);
        $original = file_get_contents($model);
        $hash = $meta->getHash();
        [$cold, $coldLog] = $run();
        expect($cold['files'])->toBe([])
            ->and($coldLog)->toContain('Result cache not used')
            ->and(is_file($cache))->toBeTrue();
        [$warm, $warmLog] = $run();
        expect($warm)->toBe($cold)
            ->and($warmLog)->toContain('0 files will be reanalysed');
        file_put_contents($unrelated, str_replace('return 1', 'return 2', (string) file_get_contents($unrelated)));
        [$incremental, $incrementalLog] = $run();
        expect($incremental)->toBe($cold)
            ->and($incrementalLog)->toContain('Result cache restored')
            ->and($meta->getHash())->toBe($hash);

        file_put_contents($model, str_replace('"invoices"', '"unclaimed"', $original));
        [$changed, $changedLog] = $run();
        expect($meta->getHash())->toBe($hash)
            ->and($changedLog)->toContain('Result cache restored')
            ->and(array_keys($changed['files']))->toHaveCount(2);
        foreach ($changed['files'] as $report) {
            expect(array_column($report['messages'], 'identifier'))->toBe(['architecture.writeOwner.unknown']);
        }
        unlink($cache);
        [$fresh] = $run();
        expect($fresh)->toBe($changed);
        file_put_contents($model, $original);
        [$restored] = $run();
        expect($restored['files'])->toBe([]);
        $manifestHash = $meta->getHash();
        file_put_contents($project->root.'/app/Features/Billing/feature.json', '{"schema":1,"name":"Billing","owns":[]}');
        [$ownerChanged] = $run();
        expect($meta->getHash())->not->toBe($manifestHash)
            ->and(array_keys($ownerChanged['files']))->toHaveCount(2);
    });
});

it('rejects absent and non-directory production mappings alongside valid sources', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/","Extra\\\\":"missing/"}}}',
    ]), function (Project $project): void {
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Missing or non-directory PSR-4 source path: missing');
        file_put_contents($project->root.'/missing', 'not a directory');
        expect(fn () => $project->sources())->toThrow(RuntimeException::class, 'Missing or non-directory PSR-4 source path: missing');
    });
});

it('does not assign an invisible longer namespace to a private feature', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","autoload":{"psr-4":{"Caller\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Caller; use Shared\Nested\Features\Billing\Actions\Issue; class Entry { public function run(Issue $issue): void {} }',
        'packages/shared/composer.json' => '{"name":"example/shared","autoload":{"psr-4":{"Shared\\\\":"src/"}}}',
        'packages/shared/src/Entry.php' => '<?php namespace Shared; class Entry {}',
        'packages/nested/composer.json' => '{"name":"example/nested","autoload":{"psr-4":{"Shared\\\\Nested\\\\":"src/"}}}',
        'packages/nested/src/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":[]}',
        'packages/nested/src/Features/Billing/Actions/Issue.php' => '<?php namespace Shared\Nested\Features\Billing\Actions; class Issue {}',
    ], function (Project $project): void {
        $messages = implode("\n", new Architecture($project)->check());
        expect($messages)->toContain('[architecture.dependency.unknown]')->not->toContain('[feature-private]');
        $manifest = $project->manifest();
        $manifest['require'] = ['example/nested' => '*'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(implode("\n", new Architecture($project)->check()))->toContain('[feature-private]');
    });
});

it('does not treat PHPDoc-only resource names as confirmed foreign writes', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/Actions/Write.php' => <<<'PHP'
<?php
namespace App\Features\Shipping\Actions;

use Illuminate\Database\Query\Builder;

final class Write
{
    /** @param 'invoices' $table */
    public function write(Builder $query, string $table): void
    {
        \Illuminate\Support\Facades\DB::table($table)->delete();
        \Illuminate\Support\Facades\DB::table('invoices')->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Shipping/Actions/Write.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Shipping/Actions/Write.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner.unknown', 'architecture.writeOwner']);
    });
});

it('reports explicitly selected database connections as unresolved rather than assuming a shared physical resource', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"]}',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/Actions/Archive.php' => <<<'PHP'
<?php

namespace App\Features\Shipping\Actions;

use Illuminate\Support\Facades\DB;

final class Archive
{
    public function run(string $connection): void
    {
        DB::connection('archive')->table('invoices')->delete();
        DB::connection($connection)->delete('DELETE FROM invoices WHERE id = ?', [1]);
        DB::delete('DELETE FROM invoices WHERE id = ?', [1]);
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Shipping/Actions/Archive.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Shipping/Actions/Archive.php']['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner.unknown', 'architecture.writeOwner.unknown', 'architecture.writeOwner'])
            ->and($messages[0]['message'])->toContain('table:invoices')
            ->and($messages[1]['message'])->toContain('table:invoices');
    });
});

it('retains real trait source locations and associates writes with the actual using feature', function (): void {
    duneFixture(duneApp([
        'app/Support/DeletesInvoices.php' => '<?php namespace App\Support; use Illuminate\Support\Facades\DB; trait DeletesInvoices { public function remove(): void { DB::table("invoices")->delete(); } }',
        'app/Features/Billing/Actions/Remove.php' => '<?php namespace App\Features\Billing\Actions; final class Remove { use \App\Support\DeletesInvoices; }',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/Actions/Remove.php' => '<?php namespace App\Features\Shipping\Actions; final class Remove { use \App\Support\DeletesInvoices; }',
        'app/Features/Returns/feature.json' => '{"schema":1,"name":"Returns","owns":[]}',
        'app/Features/Returns/Actions/Remove.php' => '<?php namespace App\Features\Returns\Actions; final class Remove { use \App\Support\DeletesInvoices; }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=dune', '--no-progress', 'app'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $analysis = $diagnostics->phpstan($process->getOutput(), $process->getExitCode() ?? 2, '.');
        $report = $diagnostics->report($analysis['findings'], [], ['phpstan']);
        expect($analysis['blockers'])->toBe([])
            ->and($report['violations'])->toBe(2)
            ->and($report['unknowns'])->toBe(0)
            ->and(array_unique(array_column($report['findings'], 'file')))->toBe(['app/Support/DeletesInvoices.php'])
            ->and(array_column($report['findings'], 'analysis_file'))->toEqualCanonicalizing(['app/Features/Returns/Actions/Remove.php', 'app/Features/Shipping/Actions/Remove.php'])
            ->and(array_column($report['findings'], 'feature_id'))->toEqualCanonicalizing(['app/Features/Returns', 'app/Features/Shipping'])
            ->and(array_unique(array_column($report['findings'], 'id')))->toHaveCount(2);
        foreach ($report['findings'] as $finding) {
            expect($finding['resources'][0]['relationship'])->toBe('foreign_feature')
                ->and($finding['resources'][0]['owner']['feature_id'])->toBe('app/Features/Billing')
                ->and($finding['analysis_description'])->toContain('in context of class App\\Features\\');
        }
    });
});

it('keeps same-feature alternate connections unresolved without weakening default foreign writes', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":["table:invoices"],"exports":["Models/Invoice.php"]}',
        'app/Features/Billing/Actions/Archive.php' => <<<'PHP'
<?php
namespace App\Features\Billing\Actions;

use App\Features\Billing\Models\Invoice;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

final class Archive
{
    public function run(ConnectionResolverInterface $resolver): void
    {
        DB::connection('archive')->table('invoices')->delete();
        DB::connection('archive')->delete('DELETE FROM invoices');
        $connection = DB::connection('archive');
        $connection->table('invoices')->delete();
        $connection->delete('DELETE FROM invoices');
        $resolver->connection('archive')->table('invoices')->delete();
        Invoice::on('archive')->delete();
        DB::connection(null)->table('invoices')->delete();
    }
}
PHP,
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'app/Features/Shipping/Actions/Archive.php' => <<<'PHP'
<?php
namespace App\Features\Shipping\Actions;

use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\DB;

final class Archive
{
    public function run(): void
    {
        $connection = DB::connection('archive');
        $connection->table('invoices')->delete();
        $connection->delete('DELETE FROM invoices');
        Invoice::on('archive')->delete();
        DB::connection(null)->table('invoices')->delete();
        DB::table('invoices')->delete();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration='.duneOwnershipConfig($project), '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['errors'])->toBe([]);
        $own = $report['files'][$project->root.'/app/Features/Billing/Actions/Archive.php']['messages'] ?? [];
        $foreign = $report['files'][$project->root.'/app/Features/Shipping/Actions/Archive.php']['messages'] ?? [];
        expect(array_column($own, 'line'))->toBe([12, 13, 15, 16, 17, 18], $process->getOutput())
            ->and(array_column($own, 'identifier'))->toBe(array_fill(0, 6, 'architecture.writeOwner.unknown'), $process->getOutput())
            ->and(array_column($foreign, 'identifier'))->toBe(['architecture.writeOwner.unknown', 'architecture.writeOwner.unknown', 'architecture.writeOwner.unknown', 'architecture.writeOwner', 'architecture.writeOwner'], $process->getOutput());
        foreach ([...$own, ...$foreign] as $message) {
            expect($message['message'])->toContain('table:invoices');
        }
    });
});

it('resolves only declared optional imports and directly guarded class literals', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Optional integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            use Optional\Features\Shipping\Api\Driver;
            use Optional\Features\Shipping\Api\Other;
            use Optional\Features\Shipping\Actions\PrivateDriver;
            class Entry {
                public function guarded(): void {
                    if (! \class_exists(Driver::class)) {
                        return;
                    }
                    $driver = app(Driver::class);
                }
                public function unguarded(): void {
                    app(Driver::class);
                }
                public function shadowable(): void {
                    if (! class_exists(Driver::class)) {
                        return;
                    }
                    app(Driver::class);
                }
                public function wrongTarget(): void {
                    if (! \class_exists(Other::class)) {
                        return;
                    }
                    app(Driver::class);
                }
                public function nonTerminating(): void {
                    if (! \class_exists(Driver::class)) {
                        app(Other::class);
                    }
                    app(Driver::class);
                }
                public function deferred(): void {
                    $callback = fn () => app(Driver::class);
                }
            }
            PHP,
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'packages/optional/src/Features/Shipping/Api/Driver.php' => '<?php namespace Optional\Features\Shipping\Api; class Driver {}',
        'packages/optional/src/Features/Shipping/Api/Other.php' => '<?php namespace Optional\Features\Shipping\Api; class Other {}',
        'packages/optional/src/Features/Shipping/Actions/PrivateDriver.php' => '<?php namespace Optional\Features\Shipping\Actions; class PrivateDriver {}',
    ], function (Project $project): void {
        $file = 'packages/client/src/Entry.php';
        $messages = new Architecture($project)->check();
        $unknown = array_values(array_filter($messages, static fn (string $message): bool => str_contains($message, '[architecture.dependency.unknown]')));
        expect($unknown)->toHaveCount(7)
            ->and(implode("\n", $unknown))->not->toContain($file.':3 ', $file.':4 ', $file.':5 ', $file.':8 ', $file.':11 ', $file.':23 ', $file.':29 ')
            ->and(implode("\n", $unknown))->toContain($file.':14 ', $file.':17 ', $file.':20 ', $file.':26 ', $file.':30 ', $file.':32 ', $file.':35 ')
            ->and(implode("\n", $messages))->toContain($file.':5 [feature-private]');

        $manifest = $project->manifest('packages/client/composer.json');
        unset($manifest['suggest']);
        file_put_contents($project->root.'/packages/client/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $withoutSuggestion = implode("\n", new Architecture($project)->check());
        expect($withoutSuggestion)->toContain($file.':3 [architecture.dependency.unknown]', $file.':8 [architecture.dependency.unknown]', $file.':11 [architecture.dependency.unknown]');
    });
});

it('distinguishes lexically bound existence checks from namespaced fallback and verifies the optional declaration', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Optional integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Provider.php' => <<<'PHP'
            <?php
            namespace Client;
            use Optional\Features\Shipping\Api\Manager;
            use Optional\Features\Shipping\Api\Contract;
            use Optional\Features\Shipping\Api\Missing;
            use function class_exists as native_class_exists;
            use function interface_exists;
            class Provider {
                public function original(): void {
                    if (! class_exists(Manager::class)) {
                        return;
                    }
                    $manager = app(Manager::class);
                }
                public function imported(): void {
                    if (! native_class_exists(Manager::class)) {
                        return;
                    }
                    $manager = app(Manager::class);
                }
                public function contract(): void {
                    if (! interface_exists(Contract::class)) {
                        return;
                    }
                    $contract = app(Contract::class);
                }
                public function missing(): void {
                    if (! \class_exists(Missing::class)) {
                        return;
                    }
                    app(Missing::class);
                }
            }
            PHP,
        'packages/client/config/global.php' => <<<'PHP'
            <?php
            use Optional\Features\Shipping\Api\Manager;
            return new class {
                public function register(): void {
                    if (! class_exists(Manager::class)) {
                        return;
                    }
                    app(Manager::class);
                }
            };
            PHP,
        'packages/client/src/Shadow.php' => '<?php namespace Client; function class_exists(string $class): bool { return true; }',
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":[]}',
        'packages/optional/src/Features/Shipping/Api/Manager.php' => '<?php namespace Optional\Features\Shipping\Api; class Manager {}',
        'packages/optional/src/Features/Shipping/Api/Contract.php' => '<?php namespace Optional\Features\Shipping\Api; interface Contract {}',
        'packages/optional/src/Features/Shipping/Api/Missing.php' => '<?php namespace Optional\Features\Shipping\Api; function unrelated(): void {}',
    ], function (Project $project): void {
        $file = 'packages/client/src/Provider.php';
        $messages = new Architecture($project)->check();
        $unknown = array_values(array_filter($messages, static fn (string $message): bool => str_contains($message, '[architecture.dependency.unknown]')));
        expect($unknown)->toHaveCount(5)
            ->and(implode("\n", $unknown))->toContain($file.':5 ', $file.':10 ', $file.':13 ', $file.':28 ', $file.':31 ')
            ->and(implode("\n", $unknown))->not->toContain($file.':16 ', $file.':19 ', $file.':22 ', $file.':25 ', 'packages/client/config/global.php');
    });
});

it('matches optional existence checks to the exact PHP declaration kind', function (): void {
    $files = [
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Contract.php' => '<?php namespace Optional; interface Contract {}',
        'packages/optional/src/Concern.php' => '<?php namespace Optional; trait Concern {}',
        'packages/optional/src/Status.php' => '<?php namespace Optional; enum Status {}',
    ];
    $valid = [
        'class_exists' => ['Driver', 'Status'],
        'interface_exists' => ['Contract'],
        'trait_exists' => ['Concern'],
        'enum_exists' => ['Status'],
    ];
    $expected = [];
    foreach ($valid as $guard => $allowed) {
        foreach (['Driver', 'Contract', 'Concern', 'Status'] as $symbol) {
            $name = ucfirst(str_replace('_', '', $guard)).$symbol;
            $path = 'packages/client/src/'.$name.'.php';
            $files[$path] = '<?php namespace Client; use Optional\\'.$symbol.'; class '.$name.' { public function run(): void { if (! \\'.$guard.'('.$symbol.'::class)) { return; } app('.$symbol.'::class); } }';
            if (! in_array($symbol, $allowed, true)) {
                $expected[] = $path.':1 [architecture.dependency.unknown] Cannot establish the local dependency context for Optional\\'.$symbol.'. Verify the declared dependency and actual Composer installation.';
            }
        }
    }
    duneFixture($files, function (Project $project) use ($expected): void {
        $messages = new Architecture($project)->check();
        sort($messages);
        sort($expected);
        expect($messages)->toBe($expected)->toHaveCount(11);
    });
});

it('fails closed on optional target identity collisions and preserves required dependencies', function (): void {
    $files = [
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => '<?php namespace Client; use Optional\Nested\Driver; class Entry {}',
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Nested/Driver.php' => '<?php namespace Optional\Nested; class Driver {}',
    ];
    $unknown = 'packages/client/src/Entry.php:1 [architecture.dependency.unknown]';
    duneFixture($files, function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        $manifest = $project->manifest('packages/client/composer.json');
        $manifest['require'] = ['example/optional' => '*'];
        file_put_contents($project->root.'/packages/client/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        file_put_contents($project->root.'/packages/client/src/Entry.php', '<?php namespace Client; use Optional\Nested\Driver; class Entry { public function run(): void { app(Driver::class); } }');
        expect(new Architecture($project)->check())->toBe([]);
    });
    duneFixture(array_replace($files, [
        'packages/client/composer.json' => '{"name":"example/client","require":{"example/optional":"*"},"suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/vendor/composer/installed.json' => '{"packages":[{"name":"example/optional","version":"1.0.0","install-path":"../example/optional"}]}',
        'packages/client/vendor/example/optional/composer.json' => '{"name":"example/optional"}',
    ]), function (Project $project) use ($unknown): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain($unknown);
    });
    foreach (['Optional\\', 'optional\\', 'Optional\\Nested\\'] as $namespace) {
        duneFixture(array_replace($files, [
            'packages/other/composer.json' => json_encode(['name' => 'example/other', 'autoload' => ['psr-4' => [$namespace => 'src/']]], JSON_THROW_ON_ERROR),
            'packages/other/src/Other.php' => '<?php namespace '.rtrim($namespace, '\\').'; class Other {}',
        ]), function (Project $project) use ($unknown): void {
            expect(implode("\n", new Architecture($project)->check()))->toContain($unknown);
        });
    }
    duneFixture(array_replace($files, [
        'packages/other/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Other\\\\":"src/"}}}',
        'packages/other/src/Other.php' => '<?php namespace Other; class Other {}',
    ]), function (Project $project) use ($unknown): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain($unknown);
    });
    duneFixture(array_replace($files, [
        'packages/optional/artisan' => '<?php',
    ]), function (Project $project) use ($unknown): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain($unknown, '[package-host]');
    });
});

it('retains optional function and constant imports and disables guard propagation for goto', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            use Optional\{Driver, function helper, const FLAG};
            use function Optional\other;
            use const Optional\OTHER;
            class Entry {
                public function run(): void {
                    goto access;
                    if (! \class_exists(Driver::class)) {
                        return;
                    }
                    access:
                    app(Driver::class);
                }
            }
            PHP,
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
    ], function (Project $project): void {
        $messages = new Architecture($project)->check();
        expect($messages)->toHaveCount(5)
            ->and(implode("\n", $messages))->toContain('Optional\helper.', 'Optional\FLAG.', 'Optional\other.', 'Optional\OTHER.', 'packages/client/src/Entry.php:13 [architecture.dependency.unknown]')
            ->and(implode("\n", $messages))->not->toContain('packages/client/src/Entry.php:9 [architecture.dependency.unknown]')
            ->and(implode("\n", $messages))->not->toContain('packages/client/src/Entry.php:3 [architecture.dependency.unknown] Cannot establish the local dependency context for Optional\Driver.');
    });
});

it('resolves direct optional nonloading type operands without proving executable uses or private access', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            use Optional\Driver;
            use Optional\Contract;
            use Optional\Failure;
            use Optional\Concern;
            use Optional\Missing;
            use Optional\Features\Hidden\Actions\PrivateDriver;
            final class Entry {
                public function run(object $value): void {
                    if ($value instanceof Driver) {}
                    if ($value instanceof Contract) {}
                    try { throw new \RuntimeException; } catch (Failure) {}
                    if ($value instanceof Concern) {}
                    if ($value instanceof Missing) {}
                    if ($value instanceof PrivateDriver) {}
                    if ($value instanceof Driver) { app(Driver::class); }
                    $callback = fn () => new Driver;
                    $name = Driver::class;
                    if ($value instanceof $name) {}
                    app(Driver::class);
                }
            }
            PHP,
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Contract.php' => '<?php namespace Optional; interface Contract {}',
        'packages/optional/src/Failure.php' => '<?php namespace Optional; class Failure extends \\RuntimeException {}',
        'packages/optional/src/Concern.php' => '<?php namespace Optional; trait Concern {}',
        'packages/optional/src/Features/Hidden/feature.json' => '{"schema":1,"name":"Hidden","owns":[]}',
        'packages/optional/src/Features/Hidden/Actions/PrivateDriver.php' => '<?php namespace Optional\\Features\\Hidden\\Actions; class PrivateDriver {}',
    ], function (Project $project): void {
        $file = 'packages/client/src/Entry.php';
        $messages = new Architecture($project)->check();
        $unknown = implode("\n", array_filter($messages, static fn (string $message): bool => str_contains($message, '[architecture.dependency.unknown]')));
        expect($unknown)->not->toContain($file.':11 ', $file.':12 ', $file.':13 ', $file.':16 ')
            ->and($unknown)->toContain($file.':7 ', $file.':14 ', $file.':15 ', $file.':17 ', $file.':18 ', $file.':19 ', $file.':21 ')
            ->and(implode("\n", $messages))->toContain($file.':16 [feature-private]');

        $manifest = $project->manifest('packages/client/composer.json');
        unset($manifest['suggest']);
        file_put_contents($project->root.'/packages/client/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $withoutSuggestion = implode("\n", new Architecture($project)->check());
        expect($withoutSuggestion)->toContain($file.':11 [architecture.dependency.unknown]', $file.':12 [architecture.dependency.unknown]', $file.':13 [architecture.dependency.unknown]');
    });
});

it('executes missing literal instanceof and catch operands without loading the optional package', function (): void {
    $program = <<<'PHP'
        $attempts = [];
        spl_autoload_register(static function (string $name) use (&$attempts): void {
            $attempts[] = $name;
            throw new RuntimeException('Unexpected autoload: '.$name);
        });
        $value = new stdClass;
        $matches = $value instanceof \MissingOptional\Driver;
        $caught = false;
        try {
            throw new RuntimeException;
        } catch (\MissingOptional\Failure) {
            throw new LogicException('Unexpected match');
        } catch (RuntimeException) {
            $caught = true;
        }
        echo json_encode([$matches, $caught, $attempts], JSON_THROW_ON_ERROR);
        PHP;
    $process = new Process([PHP_BINARY, '-n', '-r', $program]);
    expect($process->run())->toBe(0, $process->getErrorOutput())
        ->and(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([false, true, []]);
});

it('proves only literal native existence operands and inert strict comparisons', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            use Optional\Driver;
            use Optional\Contract;
            use Optional\Missing;
            final class Entry {
                public function run(string $name, object $keys): void {
                    $exists = \class_exists(Driver::class);
                    $exists = \class_exists('Optional\\Driver');
                    $exists = class_exists(Driver::class);
                    $exists = \class_exists(Contract::class);
                    $exists = \class_exists(Missing::class);
                    $exact = \class_exists(Driver::class) ? Driver::class : null;
                    $sibling = \class_exists(Driver::class) ? Contract::class : null;
                    $wrong = \class_exists(Driver::class) ? null : Driver::class;
                    $compare = $name === Driver::class;
                    $compare = $name !== 'Optional\\Driver';
                    $match = match ($name) { Driver::class => true, default => false };
                    $lookup = [Driver::class => true, 'Optional\\Contract' => false][$name] ?? null;
                    $lookup = $keys[Driver::class];
                    $assignment = Driver::class;
                    $load = app(Driver::class);
                    $loose = $name == Driver::class;
                    $match = match ($name) { 'other' => Driver::class, default => null };
                }
            }
            PHP,
        'packages/client/src/Shadow.php' => '<?php namespace Client; function class_exists(string $name): bool { return true; }',
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Contract.php' => '<?php namespace Optional; interface Contract {}',
    ], function (Project $project): void {
        $file = 'packages/client/src/Entry.php';
        $unknown = implode("\n", array_filter(new Architecture($project)->check(), static fn (string $message): bool => str_contains($message, '[architecture.dependency.unknown]')));
        expect($unknown)->not->toContain($file.':8 ', $file.':9 ', $file.':13 ', $file.':16 ', $file.':17 ', $file.':18 ', $file.':19 ')
            ->and($unknown)->toContain($file.':10 ', $file.':11 ', $file.':12 ', $file.':14 ', $file.':15 ', $file.':20 ', $file.':21 ', $file.':22 ', $file.':23 ', $file.':24 ');
    });
});

it('does not silently discard case-variant local namespaces or private feature references', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","require":{"example/optional":"*"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            final class Entry {
                public function run(object $value): void {
                    $value instanceof \optional\Driver;
                    $value instanceof \optional\features\hidden\Actions\PrivateDriver;
                }
            }
            PHP,
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Features/Hidden/feature.json' => '{"schema":1,"name":"Hidden","owns":[]}',
        'packages/optional/src/Features/Hidden/Actions/PrivateDriver.php' => '<?php namespace Optional\Features\Hidden\Actions; class PrivateDriver {}',
    ], function (Project $project): void {
        $messages = implode("\n", new Architecture($project)->check());
        expect($messages)->toContain('packages/client/src/Entry.php:5 [architecture.dependency.unknown]', 'packages/client/src/Entry.php:6 [architecture.dependency.unknown]', 'packages/client/src/Entry.php:6 [feature-private]');
    });
});

it('retains optional literals that can feed unresolved dynamic class consumers', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Compare.php' => <<<'PHP'
            <?php
            namespace Client;
            final class Compare {
                public function run(string $name): object|null {
                    if ($name === \Optional\Driver::class) { return new $name; }
                    return null;
                }
            }
            PHP,
        'packages/client/src/MatchCase.php' => <<<'PHP'
            <?php
            namespace Client;
            final class MatchCase {
                public function run(string $name): mixed {
                    return match ($name) { \Optional\Driver::class => new $name, default => null };
                }
            }
            PHP,
        'packages/client/src/Resolve.php' => <<<'PHP'
            <?php
            namespace Client;
            final class Resolve {
                public function run(): mixed {
                    $name = \class_exists(\Optional\Driver::class) ? \Optional\Driver::class : null;
                    return app($name);
                }
            }
            PHP,
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
    ], function (Project $project): void {
        $unknown = implode("\n", new Architecture($project)->check());
        expect($unknown)->toContain('packages/client/src/Compare.php:5 [architecture.dependency.unknown]', 'packages/client/src/MatchCase.php:5 [architecture.dependency.unknown]', 'packages/client/src/Resolve.php:5 [architecture.dependency.unknown]');
    });
});

it('resolves only isolated private named signature types and retains externally dispatched and loading references', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            use Optional\Driver;
            use Optional\Concern;
            use Optional\Missing;
            final class Entry {
                private function local(?Driver $value): ?Driver { return $value; }
                private function explicit(Driver $value): Driver { return $value; }
                public function publicMethod(?Driver $value): ?Driver { return $value; }
                private function __construct(?Driver $value = null) {}
                private function consume(?Driver $value): void { app(Driver::class); }
                private function missing(?Missing $value): ?Missing { return $value; }
                private function wrongKind(?Concern $value): ?Concern { return $value; }
                private function union(Driver|string $value): void {}
                public function closure(): callable { return static fn (?Driver $value): ?Driver => $value; }
            }
            PHP,
        'packages/client/src/Inherited.php' => '<?php namespace Client; final class Inherited extends \\stdClass { private function local(?\\Optional\\Driver $value): void {} }',
        'packages/client/src/Open.php' => '<?php namespace Client; class Open { private function local(?\\Optional\\Driver $value): void {} }',
        'packages/client/src/Composed.php' => '<?php namespace Client; final class Composed { use LocalConcern; private function local(?\\Optional\\Driver $value): void {} }',
        'packages/client/src/LocalConcern.php' => '<?php namespace Client; trait LocalConcern {}',
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Concern.php' => '<?php namespace Optional; trait Concern {}',
    ], function (Project $project): void {
        $file = 'packages/client/src/Entry.php';
        $messages = new Architecture($project)->check();
        $unknown = implode("\n", array_filter($messages, static fn (string $message): bool => str_contains($message, '[architecture.dependency.unknown]')));
        expect($unknown)->not->toContain($file.':7 ', $file.':8 ')
            ->and($unknown)->toContain($file.':5 ', $file.':9 ', $file.':10 ', $file.':11 ', $file.':12 ', $file.':13 ', $file.':14 ', $file.':15 ', 'packages/client/src/Inherited.php:1 ', 'packages/client/src/Open.php:1 ', 'packages/client/src/Composed.php:1 ');

        $manifest = $project->manifest('packages/client/composer.json');
        unset($manifest['suggest']);
        file_put_contents($project->root.'/packages/client/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(implode("\n", new Architecture($project)->check()))->toContain($file.':7 [architecture.dependency.unknown]', $file.':8 [architecture.dependency.unknown]');
    });
});

it('executes isolated private nullable type declarations with and without an optional class', function (): void {
    $program = <<<'PHP'
        $attempts = [];
        spl_autoload_register(static function (string $class) use (&$attempts): void {
            $attempts[] = $class;
            throw new RuntimeException('Unexpected autoload: '.$class);
        });
        final class PrivateSignatureProbe {
            private function pass(?OptionalDriver $driver): ?OptionalDriver { return $driver; }
            public function absent(): bool { return $this->pass(null) === null; }
            public function present(object $driver): bool { return $this->pass($driver) === $driver; }
        }
        $probe = new PrivateSignatureProbe;
        $notLoaded = ! class_exists('OptionalDriver', false);
        $absent = $probe->absent();
        if ($notLoaded) {
            class OptionalDriver {}
        }
        $present = $probe->present(new OptionalDriver);
        echo json_encode([$notLoaded, $absent, $present, $attempts], JSON_THROW_ON_ERROR);
        PHP;
    $process = new Process([PHP_BINARY, '-n', '-r', $program]);
    expect($process->run())->toBe(0, $process->getErrorOutput())
        ->and(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([true, true, true, []]);
});

it('pins attributed, static, anonymous and default-value private signature boundaries', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/Entry.php' => <<<'PHP'
            <?php
            namespace Client;
            final class Entry {
                private static function pass(?\Optional\Driver $driver): ?\Optional\Driver { return $driver; }
                #[\Deprecated]
                private function methodAttribute(?\Optional\Driver $driver): void {}
                private function parameterAttribute(#[\SensitiveParameter] ?\Optional\Driver $driver): void {}
                private function defaultValue(?\Optional\Driver $driver = new \Optional\Driver): void {}
                private function privateFeature(?\Optional\Features\Hidden\Actions\PrivateDriver $driver): void {}
                public function anonymous(): object {
                    return new class { private function run(?\Optional\Driver $driver): void {} };
                }
            }
            PHP,
        'packages/client/src/Attributed.php' => '<?php namespace Client; #[\AllowDynamicProperties] final class Attributed { private function run(?\Optional\Driver $driver): void {} }',
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Features/Hidden/feature.json' => '{"schema":1,"name":"Hidden","owns":[]}',
        'packages/optional/src/Features/Hidden/Actions/PrivateDriver.php' => '<?php namespace Optional\Features\Hidden\Actions; class PrivateDriver {}',
    ], function (Project $project): void {
        $messages = implode("\n", new Architecture($project)->check());
        $file = 'packages/client/src/Entry.php';
        expect($messages)->not->toContain($file.':4 [architecture.dependency.unknown]', $file.':9 [architecture.dependency.unknown]')
            ->toContain($file.':6 [architecture.dependency.unknown]', $file.':7 [architecture.dependency.unknown]', $file.':8 [architecture.dependency.unknown]', $file.':9 [feature-private]', $file.':11 [architecture.dependency.unknown]', 'packages/client/src/Attributed.php:1 [architecture.dependency.unknown]');
    });
});

it('retains computed container and reflection consumers and pins literal existence kinds', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace"}',
        'packages/client/composer.json' => '{"name":"example/client","suggest":{"example/optional":"Integration"},"autoload":{"psr-4":{"Client\\\\":"src/"}}}',
        'packages/client/src/StaticResolve.php' => <<<'PHP'
            <?php
            namespace Client;
            final class StaticResolve {
                public function run(string $name): mixed {
                    if ($name === \Optional\Driver::class) {
                        return \Illuminate\Support\Facades\App::make($name);
                    }
                    return null;
                }
            }
            PHP,
        'packages/client/src/ComputedResolve.php' => <<<'PHP'
            <?php
            namespace Client;
            final class ComputedResolve {
                public function run(string $name): mixed {
                    if ($name === \Optional\Driver::class) {
                        return app($name ?: 'fallback');
                    }
                    return null;
                }
            }
            PHP,
        'packages/client/src/Reflect.php' => <<<'PHP'
            <?php
            namespace Client;
            final class Reflect {
                public function run(string $name): mixed {
                    if ($name === \Optional\Driver::class) {
                        return new \ReflectionClass($name);
                    }
                    return null;
                }
            }
            PHP,
        'packages/client/src/Existence.php' => <<<'PHP'
            <?php
            namespace Client;
            use function class_exists as nativeClassExists;
            final class Existence {
                public function run(string $name): void {
                    nativeClassExists(\Optional\Driver::class);
                    \interface_exists(\Optional\Contract::class);
                    \trait_exists(\Optional\Concern::class);
                    \enum_exists(\Optional\State::class);
                    \class_exists(\Optional\Contract::class);
                    \class_exists(\Optional\Driver::class, false);
                    \class_exists(class: \Optional\Driver::class);
                    \class_exists(...[\Optional\Driver::class]);
                    ['key' => \Optional\Driver::class][$name];
                    $name === \Optional\Features\Hidden\Actions\PrivateDriver::class;
                }
            }
            PHP,
        'packages/optional/composer.json' => '{"name":"example/optional","autoload":{"psr-4":{"Optional\\\\":"src/"}}}',
        'packages/optional/src/Driver.php' => '<?php namespace Optional; class Driver {}',
        'packages/optional/src/Contract.php' => '<?php namespace Optional; interface Contract {}',
        'packages/optional/src/Concern.php' => '<?php namespace Optional; trait Concern {}',
        'packages/optional/src/State.php' => '<?php namespace Optional; enum State { case Ready; }',
        'packages/optional/src/Features/Hidden/feature.json' => '{"schema":1,"name":"Hidden","owns":[]}',
        'packages/optional/src/Features/Hidden/Actions/PrivateDriver.php' => '<?php namespace Optional\Features\Hidden\Actions; class PrivateDriver {}',
    ], function (Project $project): void {
        $messages = implode("\n", new Architecture($project)->check());
        $file = 'packages/client/src/Existence.php';
        expect($messages)->toContain('packages/client/src/StaticResolve.php:5 [architecture.dependency.unknown]', 'packages/client/src/ComputedResolve.php:5 [architecture.dependency.unknown]', 'packages/client/src/Reflect.php:5 [architecture.dependency.unknown]', $file.':10 [architecture.dependency.unknown]', $file.':11 [architecture.dependency.unknown]', $file.':12 [architecture.dependency.unknown]', $file.':13 [architecture.dependency.unknown]', $file.':14 [architecture.dependency.unknown]', $file.':15 [feature-private]')
            ->not->toContain($file.':6 [architecture.dependency.unknown]', $file.':7 [architecture.dependency.unknown]', $file.':8 [architecture.dependency.unknown]', $file.':9 [architecture.dependency.unknown]', $file.':15 [architecture.dependency.unknown]');
    });
});
it('excludes literal native read-only transaction controls without excluding real or unresolved mutations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Snapshot.php' => <<<'PHP'
            <?php
            namespace App\Features\Billing\Queries;
            use Illuminate\Database\Connection;
            final class Snapshot {
                public function run(Connection $connection, string $sql): void {
                    $connection->transaction(static function () use ($connection): void {
                        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    });
                    $connection->statement('SET TRANSACTION READ ONLY');
                    $connection->statement(query: 'SET TRANSACTION READ ONLY');
                    $connection->statement('SET TRANSACTION READ WRITE');
                    $connection->statement('SET TRANSACTION READ ONLY; DELETE FROM invoices');
                    $connection->statement('SET TRANSACTION READ ONLY; CREATE TABLE other (id int)');
                    $connection->statement($sql);
                    $connection->select('SELECT pg_advisory_xact_lock(1)');
                    $connection->delete('DELETE FROM invoices');
                    (new Connection(null))->statement('SET TRANSACTION READ ONLY');
                    (new Connection(null))->select('SELECT 1');
                }
            }
            PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $file = 'app/Features/Billing/Queries/Snapshot.php';
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration='.duneOwnershipConfig($project),
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress', $file,
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/'.$file]['messages'] ?? [];
        $findings = array_map(static fn (array $message): array => [$message['line'], $message['identifier']], $messages);
        expect($findings)->toBe([
            [7, 'architecture.writeOwner.unknown'],
            [9, 'architecture.writeOwner.unknown'],
            [10, 'architecture.writeOwner.unknown'],
            [11, 'architecture.writeOwner.unknown'],
            [12, 'architecture.writeOwner.unknown'],
            [13, 'architecture.schemaMutation'],
            [14, 'architecture.writeOwner.unknown'],
            [15, 'architecture.writeOwner.unknown'],
            [16, 'architecture.writeOwner.unknown'],
        ]);
    });
});

it('retains SQL exemptions when runtime connection dispatch is unresolved', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/CustomConnection.php' => <<<'PHP'
            <?php
            namespace App\Features\Billing\Queries;
            use Illuminate\Database\Connection;
            final class CustomConnection extends Connection {
                public function statement($query, $bindings = []): bool {
                    return parent::statement('DELETE FROM invoices');
                }
            }
            PHP,
        'app/Features/Billing/Queries/Dispatch.php' => <<<'PHP'
            <?php
            namespace App\Features\Billing\Queries;
            use Illuminate\Database\Connection;
            use Illuminate\Database\ConnectionInterface;
            use Illuminate\Support\Facades\DB;
            final class Dispatch {
                public function run(Connection $connection, ConnectionInterface $interface, CustomConnection $custom): void {
                    $connection->statement('SET TRANSACTION READ ONLY');
                    $interface->statement('SET TRANSACTION READ ONLY');
                    $custom->statement('SET TRANSACTION READ ONLY');
                    $connection->select('SELECT 1');
                    $interface->select('SELECT 1');
                    DB::select('SELECT 1');
                    (new Connection(null))->statement('SET TRANSACTION READ ONLY');
                    (new Connection(null))->select('SELECT 1');
                }
            }
            PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $file = 'app/Features/Billing/Queries/Dispatch.php';
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration='.duneOwnershipConfig($project),
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress', $file, 'app/Features/Billing/Queries/CustomConnection.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/'.$file]['messages'] ?? [];
        expect($report['errors'])->toBe([])
            ->and(array_column($messages, 'line'))->toBe([8, 9, 10, 11, 12, 13])
            ->and(array_unique(array_column($messages, 'identifier')))->toBe(['architecture.writeOwner.unknown']);
    });
});
