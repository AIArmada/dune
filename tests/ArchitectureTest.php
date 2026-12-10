<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;
use AIArmada\Dune\CatalogSet;
use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\DiagnosticRules;
use AIArmada\Dune\Diagnostics;
use AIArmada\Dune\Drivers\ProcessRunner;
use AIArmada\Dune\Installer;
use AIArmada\Dune\JsonDocument;
use AIArmada\Dune\OwnershipCacheMeta;
use AIArmada\Dune\OwnershipRule;
use AIArmada\Dune\ProcessFailure;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use AIArmada\Dune\Scaffolder;
use AIArmada\Dune\SqlSafety;
use AIArmada\Dune\VerificationMap;
use Symfony\Component\Process\Process;

function duneFixture(array $files, Closure $test): void
{
    $root = sys_get_temp_dir().'/dune-'.bin2hex(random_bytes(8));
    mkdir($root);
    try {
        foreach ($files as $path => $content) {
            $file = $root.'/'.$path;
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, $content);
        }
        $test(new Project($root));
    } finally {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
}

function duneApp(array $extra = []): array
{
    return array_replace([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"test":["pest --parallel"]}}',
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]}}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue {}',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public string $id) {} }',
    ], $extra);
}

it('accepts valid feature boundaries and ownership', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('looks up a declared resource deterministically using the canonical project catalog', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Second","App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"store:billing":["App\\\\Features\\\\Billing\\\\Actions\\\\Second"]}}',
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
            'writers' => ['App\Features\Billing\Actions\Issue', 'App\Features\Billing\Actions\Second'],
        ]);
        $store = new Process([...$command, 'store:billing'], $project->root);
        $store->mustRun();
        expect(json_decode($store->getOutput(), true, 512, JSON_THROW_ON_ERROR)['writers'])->toBe(['App\Features\Billing\Actions\Second']);
        $manifestPath = $project->root.'/app/Features/Billing/feature.json';
        $manifest = $project->manifest('app/Features/Billing/feature.json');
        $manifest['owns'] = array_reverse($manifest['owns'], true);
        $manifest['owns']['table:invoices'] = array_reverse($manifest['owns']['table:invoices']);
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

it('rejects private cross-feature dependencies and undeclared tables', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "other"; }',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; use Illuminate\\Http\\Request; class InvoiceId { public Request $request; }',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Actions; use App\\Features\\Billing\\Models\\Invoice; final readonly class Ship { public function run(Invoice $invoice): void { sleep(1); } }',
    ]), function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[feature-private]', '[model-table]', '[banned-footgun]');
    });
});

it('rejects duplicate ownership', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{"table:invoices":["App\\\\Features\\\\Shipping\\\\Actions\\\\Ship"]}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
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
            ->and($project->manifest()['scripts']['test'])->toBe(['Composer\\Config::disableProcessTimeout', '@dune:check', '@dune:tests'])
            ->and($installer->drift())->toBe([]);
        file_put_contents($project->root.'/.dune/phpstan.neon', "parameters:\n    level: 0\n");
        expect(implode("\n", $installer->drift()))->toContain('.dune/phpstan.neon');
    });
});

it('rejects package dependencies on the host application', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Library; use App\\Models\\User; final class Thing { public function run(User $user): void {} }',
    ], function (Project $project): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain('[package-host]');
    });
});

it('rejects invalid platform dependencies, module boot and verification violations', function (): void {
    duneFixture(duneApp([
        'app/Platform/Registry.php' => '<?php declare(strict_types=1); namespace App\\Platform; use App\\Features\\Billing\\Actions\\Issue; final class Registry {}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule { public function boot(): void {} }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; class Issue { public function run(): void { /* narration */ env("X"); resolve("Y"); /* @phpstan-ignore-next-line */ } }',
        'app/Features/Billing/Actions/Wrong.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Other {}',
    ]), function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[layer-direction]', '[manifest]', '[banned-footgun]', '[no-suppression]', '[namespace-path]');
    });
});

it('does not allow removing the mandatory test runner or managed scripts', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $manifest = $project->manifest();
        $manifest['scripts']['test'] = ['@dune:check'];
        unset($manifest['scripts']['dune:analyse']);
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(implode("\n", $installer->drift()))->toContain('dune:analyse', 'full Pest suite');
    });
});

it('enforces declared durable write ownership through PHPStan', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { $query->from("invoices")->insert(["id" => 1]); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; final readonly class Bad { public function run(Builder $query): void { $query->from("invoices")->insert(["id" => 1]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $run = static function (string $file) use ($project): Process {
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', $file], $project->root);
            $process->run();

            return $process;
        };
        $valid = $run('app/Features/Billing/Actions/Issue.php');
        expect($valid->getOutput().$valid->getErrorOutput())->not->toContain('architecture.writeOwner');
        expect($valid->isSuccessful())->toBeTrue();
        $invalid = $run('app/Features/Billing/Queries/Bad.php');
        expect($invalid->isSuccessful())->toBeFalse()
            ->and($invalid->getOutput())->toContain('architecture.writeOwner', 'table:invoices');
        $report = json_decode($invalid->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $file = array_first($report['files']);
        $message = $file['messages'][0]['message'];
        expect($message)->toContain('Caller: App\\Features\\Billing\\Queries\\Bad', 'owner App\\Features\\Billing', 'authorized writers: App\\Features\\Billing\\Actions\\Issue', 'Manifest: app/Features/Billing/feature.json');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query, string $table): void { $query->from($table)->insert(["id" => 1]); } }');
        $unresolved = $run('app/Features/Billing/Actions/Issue.php');
        expect($unresolved->isSuccessful())->toBeFalse()
            ->and($unresolved->getOutput())->toContain('architecture.writeOwner', 'unresolved resource');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query, string $table): void { $query->from("invoices")->from($table)->insert(["id" => 1]); $query->from("invoices")->fromRaw("other")->delete(); } }');
        $overridden = $run('app/Features/Billing/Actions/Issue.php');
        $messages = json_decode($overridden->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($overridden->isSuccessful())->toBeFalse()
            ->and($messages['totals']['file_errors'])->toBe(2)
            ->and($overridden->getOutput())->toContain('architecture.writeOwner', 'unresolved resource');
    });
});

it('rejects package models without explicit tables and debug helpers without mandating strict types', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Models/Record.php' => '<?php declare(strict_types=1); namespace Example\\Library\\Models; final class Record extends \\Illuminate\\Database\\Eloquent\\Model {}',
        'src/Cache/Bad.php' => '<?php namespace Example\\Library\\Cache; final class Bad { public function run(): void { var_dump("debug"); } }',
    ], function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[model-table]', '[banned-footgun]');
    });
});

it('permits package models with explicit literal tables or a configuration-backed getter', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Models/Record.php' => '<?php declare(strict_types=1); namespace Example\\Library\\Models; final class Record extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "records"; }',
        'src/Models/Other.php' => '<?php declare(strict_types=1); namespace Example\\Library\\Models; final class Other extends \\Illuminate\\Database\\Eloquent\\Model { public function getTable(): string { return (string) config("library.table"); } }',
    ], function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('rejects duplicate extension registrations and test suppression shortcuts', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{},"extensions":{"tools":["App\\\\Features\\\\Billing\\\\Extensions\\\\Tool","App\\\\Features\\\\Billing\\\\Extensions\\\\Tool"]}}',
        'app/Features/Billing/Extensions/Tool.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Extensions; final class Tool {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid extension');
    });

    duneFixture(duneApp(['tests/BadTest.php' => '<?php declare(strict_types=1); todo("missing"); it("skipped")->skipIf(true);']), function (Project $project): void {
        expect(new Architecture($project)->check())->toHaveCount(2);
    });
});

it('enforces explicit feature HTTP route groups including nested groups', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/web.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["web"])->group(function (): void { Route::prefix("billing")->name("billing.")->group(function (): void { Route::get("/", fn () => "ok"); }); });',
        'app/Features/Billing/Routes/api.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::group(["middleware" => "api", "prefix" => "billing", "as" => "billing."], function (): void { Route::get("/", fn () => "ok"); });',
        'app/Features/Billing/Routes/named.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::group(routes: function (): void { Route::get("/", fn () => "ok"); }, attributes: ["middleware" => "api", "prefix" => "billing", "as" => "billing."]);',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Routes/web.php', '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::get("/", fn () => "bad");');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[route-group]');
    });
});

it('protects generated Laravel cache files in managed tooling configurations', function (): void {
    duneFixture(duneApp(['bootstrap/cache/services.php' => '<?php return array();']), function (Project $project): void {
        $files = new Installer($project)->managedFiles();
        expect($files['.dune/pint.json'])->toContain('bootstrap/cache')
            ->and($files['.dune/rector.php'])->toContain('bootstrap/cache/*');
        expect($project->phpFiles('bootstrap'))->toBe([]);
    });
});

it('rejects a production Dune dependency and runtime imports while allowing development installation', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","require":{"aiarmada/dune":"*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use AIArmada\\Dune\\Architecture; final readonly class Issue { public function run(Architecture $architecture): void {} }',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'require-dev')
            ->and(implode("\n", new Architecture($project)->check()))->toContain('[development-only]', 'Consumer runtime code');
    });
});

it('rejects application model table overrides and compatibility aliases', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function getTable(): string { return "other"; } }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue { public function run(): void { class_alias(self::class, "OldIssue"); } }',
    ]), function (Project $project): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]', '[banned-footgun]');
    });
});

it('checks literal class references, fully qualified PHPDoc types and injected SDK clients', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Actions; use Illuminate\\Http\\Client\\Factory; final readonly class Ship { public function run(Factory $http): bool { return class_exists("App\\\\Features\\\\Billing\\\\Models\\\\Invoice"); } }',
        'app/Features/Shipping/Api/Result.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Api; final readonly class Result { /** @param list<\\App\\Features\\Billing\\Models\\Invoice> $items */ public function __construct(public array $items) {} }',
        'app/Features/Shipping/Api/Response.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Api; final readonly class Response { public function __construct(public \\Psr\\Http\\Message\\ResponseInterface $response) {} }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'Ship.php:1 [feature-private]',
            'Ship.php:1 [layer-direction]',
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

it('preserves custom test steps after the mandatory strict Pest gate', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"test":["pest --parallel","@integration"],"integration":"php verify.php"}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        expect($project->manifest()['scripts']['test'])->toBe(['Composer\\Config::disableProcessTimeout', '@dune:check', '@dune:tests', '@integration'])
            ->and($installer->drift())->toBe([]);
        $manifest = $project->manifest();
        $manifest['scripts']['test'] = ['@dune:check', 'pest', '@dune:tests'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(implode("\n", $installer->drift()))->toContain('full Pest suite');
    });
});

it('rejects private feature imports across monorepo packages while allowing their public API', function (): void {
    duneFixture(duneApp([
        'packages/billing/composer.json' => '{"name":"example/billing","autoload":{"psr-4":{"Example\\\\Billing\\\\":"src/"}}}',
        'packages/billing/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{}}',
        'packages/billing/src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger; final class FeatureModule implements \\Example\\Billing\\Platform\\FeatureModule {}',
        'packages/billing/src/Features/Ledger/Api/Balance.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger\\Api; class Balance { public function __construct(public \\Illuminate\\Support\\Collection $entries) {} }',
        'packages/billing/src/Features/Ledger/Actions/Adjust.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger\\Actions; class Adjust {}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Example\\Billing\\Features\\Ledger\\Api\\Balance; class Issue { public function run(Balance $balance): void {} }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Example\\Billing\\Features\\Ledger\\Actions\\Adjust; final readonly class Issue { public function run(Adjust $adjust): void {} }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[feature-private]', 'Cross-package feature access');
    });
});

it('rejects duplicate logical resource ownership across modular package source roots', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{"table:invoices":["Example\\\\Ledger\\\\Features\\\\Ledger\\\\Actions\\\\Write"]}}',
        'packages/ledger/src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Features\\Ledger; final class FeatureModule implements \\Example\\Ledger\\Platform\\FeatureModule {}',
        'packages/ledger/src/Features/Ledger/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Features\\Ledger\\Actions; final readonly class Write {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Duplicate resource across project source roots');
    });
});

it('rejects known foreign writes from single-capability packages and root configuration', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Write { public function run(Builder $query): void { $query->from("invoices")->insert(["id" => 1]); } }',
        'config/bad.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Query\\Builder; return static function (Builder $query): void { $query->from("invoices")->delete(); };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'packages/ledger/src/Actions/Write.php', 'config/bad.php'], $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'belongs to', 'Manifest: app/Features/Billing/feature.json', 'not permitted in root route, configuration or bootstrap');
    });
});

it('directs a same-root foreign writer to the existing owning feature and its public API', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping; final class FeatureServiceProvider extends \App\Platform\FeatureModule {}',
        'app/Features/Shipping/Actions/Record.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping\Actions; use Illuminate\Database\Connection; final readonly class Record { public function run(Connection $db): void { $db->table("invoices")->insert(["id" => 1]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Shipping/Actions/Record.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $file = array_first($report['files']);
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($file['messages'], 'identifier'))->toBe(['architecture.writeOwner'])
            ->and($file['messages'][0]['message'])->toContain('Caller: App\\Features\\Shipping\\Actions\\Record', 'owner App\\Features\\Billing', 'authorized writers: App\\Features\\Billing\\Actions\\Issue', 'Manifest: app/Features/Billing/feature.json', 'Delegate table:invoices through the owning feature public API.');
    });
});

it('requires concrete declared manifest classes rather than placeholder files', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; abstract class Issue {}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Manifest class is missing or abstract');
    });
    duneFixture(duneApp([
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Manifest class is missing or abstract');
    });
});

it('rejects live database table prefix mutation while retaining configured connection reads and owned writes', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use Illuminate\Database\Connection; final readonly class Issue { public function run(Connection $db): void { $db->table("invoices")->insert(["id" => 1, "prefix" => $db->getTablePrefix()]); } }',
        'app/Features/Billing/Actions/Retarget.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use Illuminate\Database\Connection; final readonly class Retarget { public function run(Connection $db): \Closure { $db->setTablePrefix("other_"); return $db->setTablePrefix(...); } public function capture(Connection $db): \Closure { return \Closure::fromCallable([$db, "setTablePrefix"]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Actions/Retarget.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner', 'architecture.writeOwner', 'architecture.writeOwner'])
            ->and($process->getOutput())->toContain('Changing a live database connection table prefix', 'first-class callables', 'dynamic callables');
    });
});

it('rejects stock Laravel grammar and temporary prefix retargeting including indirect calls', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Retarget.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\Grammar as QueryGrammar;
use Illuminate\Database\Schema\Grammars\Grammar as SchemaGrammar;
use Illuminate\Support\Facades\DB;
final readonly class Retarget {
    public function direct(Connection $db, QueryGrammar $query, SchemaGrammar $schema): void {
        $db->getQueryGrammar()->setTablePrefix('other_');
        $schema->setTablePrefix('other_');
        $db->setQueryGrammar($query);
        $db->setSchemaGrammar($schema);
        DB::setTablePrefix('other_');
    }
    public function temporary(Connection $db): mixed {
        return $db->withoutTablePrefix(static fn (): int => 1);
    }
    public function firstClass(Connection $db): \Closure {
        return $db->getQueryGrammar()->setTablePrefix(...);
    }
    public function temporaryCallable(Connection $db): \Closure {
        return $db->withoutTablePrefix(...);
    }
    public function capture(QueryGrammar $grammar): \Closure {
        return \Closure::fromCallable([$grammar, 'setTablePrefix']);
    }
    public function dynamic(Connection $db): void {
        call_user_func([$db, 'setTablePrefix'], 'other_');
    }
    public function unknown(mixed $db): void {
        $db->setTablePrefix('other_');
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Retarget.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['errors'])->toBe([])
            ->and(array_column($messages, 'identifier'))->toBe(array_fill(0, 11, 'architecture.writeOwner'));
    });
});

it('rejects quiet native writes outside an owning action and abstract model persistence declarations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; final readonly class Issue { public function run(Invoice $invoice): void { $invoice->saveQuietly(); $invoice->deleteQuietly(); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Queries; use App\Features\Billing\Models\Invoice; final readonly class Bad { public function run(Invoice $invoice): void { $invoice->saveQuietly(); $invoice->deleteQuietly(); } }',
        'app/Features/Billing/Persistence/GuardedInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Persistence; abstract class GuardedInvoice extends \Illuminate\Database\Eloquent\Model { public function save(array $options = []): bool { return parent::save($options); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php', 'app/Features/Billing/Models/Invoice.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner', 'architecture.writeOwner'])
            ->and($process->getOutput())->toContain('table:invoices');
        $manifest = $project->manifest('app/Features/Billing/feature.json');
        $manifest['owns']['table:invoices'][] = 'App\\Features\\Billing\\Persistence\\GuardedInvoice';
        file_put_contents($project->root.'/app/Features/Billing/feature.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Manifest class is missing or abstract');
    });
});

it('accepts explicit concrete native model lifecycle writers without granting other writes', function (): void {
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
    $manifest = json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => ['table:invoices' => ['App\\Features\\Billing\\Actions\\Issue', 'App\\Features\\Billing\\Models\\Invoice']]], JSON_THROW_ON_ERROR);
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => $manifest,
        'app/Features/Billing/Models/Invoice.php' => $model,
        'app/Features/Billing/Actions/Issue.php' => $action,
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Models/Invoice.php'], $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
    });
});

it('rejects native lifecycle declarations for nonfinal classes and unrelated resources', function (): void {
    $model = '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function delete(): ?bool { return parent::delete(); } }';
    $name = 'App\Features\Billing\Models\Invoice';
    foreach ([
        [str_replace('final class', 'class', $model), 'table:invoices'],
        [str_replace('protected $table = "invoices";', 'protected $table = "other";', $model), 'table:invoices'],
        [$model, 'table:other'],
        [$model, 'store:invoices'],
        [str_replace('public function delete()', 'public static function delete()', $model), 'table:invoices'],
        [str_replace('return parent::delete();', 'return true;', $model), 'table:invoices'],
        [str_replace('return parent::delete();', '$escape = fn () => parent::delete(); return $escape();', $model), 'table:invoices'],
    ] as [$source, $resource]) {
        duneFixture(duneApp([
            'app/Features/Billing/Models/Invoice.php' => $source,
            'app/Features/Billing/feature.json' => json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => [$resource => [$name]]], JSON_THROW_ON_ERROR),
        ]), function (Project $project): void {
            expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid native model lifecycle writer');
        });
    }
});

it('requires every finite configured table to declare its native model lifecycle writer', function (): void {
    $writer = 'Example\Library\Features\Ledger\Models\Entry';
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Features/Ledger/feature.json' => json_encode(['schema' => 1, 'name' => 'Ledger', 'owns' => ['table:entries' => [$writer], 'table:custom_entries' => [$writer]]], JSON_THROW_ON_ERROR),
        'src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger; final class FeatureModule implements \Example\Library\Platform\FeatureModule { public function register(\Illuminate\Contracts\Foundation\Application $app): void {} public function boot(\Illuminate\Contracts\Foundation\Application $app): void {} }',
        'src/Features/Ledger/Models/Entry.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return match(config("ledger.table", "entries")) { "entries" => "entries", "custom_entries" => "custom_entries", default => throw new \RuntimeException("Undeclared table") }; } /** @param array<string, mixed> $options */ public function save(array $options = []): bool { return $this->getConnection()->transaction(fn (): bool => parent::save($options)); } public function delete(): ?bool { return parent::delete(); } }',
    ], function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'src/Features/Ledger/Models/Entry.php'], $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
        $scaffolder = new Scaffolder($project);
        $scaffolder->plan($scaffolder->platform('src/', false), true);
        $probe = <<<'PHP'
require $argv[1];
$root = $argv[2];
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Example\\Library\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
$catalog = \Example\Library\Platform\CatalogScanner::scan($root.'/src', 'Example\\Library', 'FeatureModule');
echo json_encode($catalog['writes'], JSON_THROW_ON_ERROR);
PHP;
        $runtime = new Process([PHP_BINARY, '-r', $probe, dirname(__DIR__).'/vendor/autoload.php', $project->root], $project->root);
        $runtime->mustRun();
        $writer = 'Example\Library\Features\Ledger\Models\Entry';
        expect(json_decode($runtime->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([$writer => ['table:entries', 'table:custom_entries']]);
        $path = 'src/Features/Ledger/feature.json';
        $manifest = $project->manifest($path);
        unset($manifest['owns']['table:custom_entries']);
        file_put_contents($project->root.'/'.$path, json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'must declare all possible model tables');
        $runtime->mustRun();
        expect(json_decode($runtime->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([$writer => ['table:entries']]);
    });
});

it('rejects non-lifecycle writes and model transactions even from declared lifecycle models', function (): void {
    $model = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
final class Invoice extends Model
{
    protected $table = 'invoices';
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        $escaped = fn (): bool => parent::save($options);
        return $escaped();
    }
    public function delete(): ?bool { return parent::delete(); }
    public function bypass(): void { DB::table('invoices')->delete(); }
    public function wrongHook(): ?bool { return parent::delete(); }
    public function wrongTransaction(): void { $this->getConnection()->transaction(fn (): bool => true); }
}
PHP;
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => $model,
        'app/Features/Billing/feature.json' => json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => ['table:invoices' => ['App\Features\Billing\Actions\Issue', 'App\Features\Billing\Models\Invoice']]], JSON_THROW_ON_ERROR),
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Models/Invoice.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner', 'architecture.writeOwner', 'architecture.writeOwner', 'architecture.transactionOwner']);
    });
});

it('denies unsupported low-level model persistence methods in lifecycle writers', function (): void {
    $model = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
final class Invoice extends Model
{
    protected $table = 'invoices';
    public function delete(): ?bool { return parent::delete(); }
    protected function performInsert(Builder $query): bool { return parent::performInsert($query); }
    protected function performUpdate(Builder $query): bool { return parent::performUpdate($query); }
}
PHP;
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => $model,
        'app/Features/Billing/feature.json' => json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => ['table:invoices' => ['App\Features\Billing\Actions\Issue', 'App\Features\Billing\Models\Invoice']]], JSON_THROW_ON_ERROR),
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Models/Invoice.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_values(array_filter(array_column($messages, 'identifier'), static fn (string $id): bool => $id === 'architecture.writeOwner')))->toBe(['architecture.writeOwner', 'architecture.writeOwner']);
    });
});

it('denies native lifecycle transactions when either connection accessor is overridden', function (): void {
    $model = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\ConnectionInterface;
final class Invoice extends Model
{
    protected $table = 'invoices';
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }
    public function delete(): ?bool { return parent::delete(); }
    /** @param string|null $connection */
    public static function resolveConnection($connection = null): ConnectionInterface
    {
        return parent::resolveConnection($connection);
    }
}
PHP;
    $override = <<<'PHP'
    public function getConnection(): ConnectionInterface
    {
        return parent::getConnection();
    }
PHP;
    $alternative = str_replace(<<<'PHP'
    /** @param string|null $connection */
    public static function resolveConnection($connection = null): ConnectionInterface
    {
        return parent::resolveConnection($connection);
    }
PHP, $override, $model);
    foreach ([$model, $alternative] as $source) {
        duneFixture(duneApp([
            'app/Features/Billing/Models/Invoice.php' => $source,
            'app/Features/Billing/feature.json' => json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => ['table:invoices' => ['App\Features\Billing\Actions\Issue', 'App\Features\Billing\Models\Invoice']]], JSON_THROW_ON_ERROR),
        ]), function (Project $project): void {
            expect(new Architecture($project)->check())->toBe([]);
            new Installer($project)->install();
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Models/Invoice.php'], $project->root);
            $process->run();
            $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
            expect($process->isSuccessful())->toBeFalse()
                ->and(array_column($messages, 'identifier'))->toContain('architecture.transactionOwner', 'architecture.writeOwner');
        });
    }
});

it('rejects native parent mutations and transactions injected by traits even when a model declares another valid lifecycle', function (): void {
    $model = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Model;
final class Invoice extends Model
{
    use ImportedSave;
    protected $table = 'invoices';
    public function delete(): ?bool { return parent::delete(); }
}
PHP;
    foreach (['return parent::save($options);', 'return $this->getConnection()->transaction(fn (): bool => parent::save($options));'] as $body) {
        $trait = '<?php declare(strict_types=1); namespace App\Features\Billing\Models; trait ImportedSave { /** @param array<string, mixed> $options */ public function save(array $options = []): bool { '.$body.' } }';
        duneFixture(duneApp([
            'app/Features/Billing/Models/Invoice.php' => $model,
            'app/Features/Billing/Models/ImportedSave.php' => $trait,
            'app/Features/Billing/feature.json' => json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => ['table:invoices' => ['App\Features\Billing\Actions\Issue', 'App\Features\Billing\Models\Invoice']]], JSON_THROW_ON_ERROR),
        ]), function (Project $project) use ($body): void {
            expect(new Architecture($project)->check())->toBe([]);
            new Installer($project)->install();
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Models/Invoice.php', 'app/Features/Billing/Models/ImportedSave.php'], $project->root);
            $process->run();
            $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $messages = array_merge(...array_column(array_values($report['files']), 'messages'));
            expect($process->isSuccessful())->toBeFalse()
                ->and(array_column($messages, 'identifier'))->toContain('architecture.writeOwner');
            if (str_contains($body, 'transaction')) {
                expect(array_column($messages, 'identifier'))->toContain('architecture.transactionOwner');
            }
        });
    }
});

it('keeps generated runtime catalog literal lifecycle table checks aligned with static declarations', function (): void {
    $model = <<<'PHP'
<?php declare(strict_types=1);
namespace App\Features\Billing\Models;
use Illuminate\Database\Eloquent\Model;
final class Invoice extends Model
{
    protected $table = 'invoices';
    public function delete(): ?bool { return parent::delete(); }
}
PHP;
    $probe = <<<'PHP'
require $argv[1];
$root = $argv[2];
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
try {
    $catalog = \App\Platform\CatalogScanner::scan($root.'/app', 'App', 'FeatureServiceProvider');
    echo json_encode($catalog['writes'], JSON_THROW_ON_ERROR);
} catch (\RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage());
    exit(1);
}
PHP;
    foreach ([
        [$model, 'table:invoices', true, false],
        [$model, 'table:foreign', false, false],
        [$model, 'store:invoices', false, false],
        [str_replace('public function delete()', 'public function setTable($table) { return $this; } public function delete()', $model), 'table:invoices', false, false],
        [str_replace('public function delete()', 'public function getTable(): string { return "invoices"; } public function delete()', $model), 'table:invoices', false, false],
        [str_replace('public function delete(): ?bool { return parent::delete(); }', 'use ImportedDelete;', $model), 'table:invoices', false, true],
    ] as [$source, $resource, $valid, $trait]) {
        $writer = 'App\Features\Billing\Models\Invoice';
        $files = duneApp([
            'app/Features/Billing/Models/Invoice.php' => $source,
            'app/Features/Billing/feature.json' => json_encode(['schema' => 1, 'name' => 'Billing', 'owns' => [$resource => [$writer]]], JSON_THROW_ON_ERROR),
        ]);
        if ($trait) {
            $files['app/Features/Billing/Models/ImportedDelete.php'] = '<?php declare(strict_types=1); namespace App\Features\Billing\Models; trait ImportedDelete { public function delete(): ?bool { return parent::delete(); } }';
        }
        duneFixture($files, function (Project $project) use ($probe, $valid, $writer, $resource): void {
            $scaffolder = new Scaffolder($project);
            $scaffolder->plan($scaffolder->platform('app/', true), true);
            $process = new Process([PHP_BINARY, '-r', $probe, dirname(__DIR__).'/vendor/autoload.php', $project->root], $project->root);
            $process->run();
            if ($valid) {
                expect(new Architecture($project)->check())->toBe([])
                    ->and($process->isSuccessful())->toBeTrue($process->getErrorOutput())
                    ->and(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([$writer => [$resource]]);
            } else {
                expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid native model lifecycle writer')
                    ->and($process->isSuccessful())->toBeFalse()
                    ->and($process->getErrorOutput())->toContain('Invalid native model lifecycle');
            }
        });
    }
});

it('rejects manual feature registration in application bootstrap and package providers', function (): void {
    duneFixture(duneApp([
        'bootstrap/providers.php' => '<?php declare(strict_types=1); return [\\App\\Features\\Billing\\FeatureServiceProvider::class];',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{}}',
        'packages/ledger/src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Features\\Ledger; final class FeatureModule implements \\Example\\Ledger\\Platform\\FeatureModule {}',
        'packages/ledger/src/LedgerServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; use Example\\Ledger\\Features\\Ledger\\FeatureModule; final class LedgerServiceProvider { public function modules(): array { return [FeatureModule::class]; } }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('bootstrap/providers.php:1 [feature-private]', 'LedgerServiceProvider.php:1 [feature-private]');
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

it('rejects native process execution and static container service location in actions', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Support\\Facades\\App; final readonly class Issue { public function run(): void { App::make("service"); ("sleep")(1); shell_exec("example"); } }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('Inject action dependencies', 'Replace sleep()', '[layer-direction]');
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

it('invalidates PHPStan ownership metadata when only the manifest changes', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { $query->from("invoices")->insert(["id" => 1]); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $meta = new OwnershipCacheMeta($project->root);
        $original = $meta->getHash();
        $run = static function () use ($project): Process {
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php'], $project->root);
            $process->run();

            return $process;
        };
        expect($run()->isSuccessful())->toBeTrue();
        $file = $project->root.'/app/Features/Billing/feature.json';
        file_put_contents($file, '{"schema":1,"name":"Billing","owns":{}}');
        expect($meta->getHash())->not->toBe($original);
        $invalid = $run();
        expect($invalid->isSuccessful())->toBeFalse()
            ->and($invalid->getOutput())->toContain('architecture.writeOwner');
    });
});

it('enforces action-owned transaction boundaries and migration-only schema mutations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\ConnectionInterface; final readonly class Issue { public function run(ConnectionInterface $db): void { $db->transaction(static fn (): int => 1); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Schema\\PostgresBuilder; final readonly class Bad { public function run(ConnectionInterface $db, PostgresBuilder $schema): void { $db->transaction(static fn (): int => 1); $schema->drop("invoices"); $schema->dropAllTypes(); $schema->createDatabase("unowned"); $schema->dropDatabaseIfExists("unowned"); } }',
        'database/seeders/BadSeeder.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Schema\\Builder; function seed_schema(Builder $schema): void { $schema->drop("invoices"); }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php', 'database/seeders/BadSeeder.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['totals']['file_errors'])->toBe(6)
            ->and($process->getOutput())->toContain('architecture.transactionOwner', 'architecture.schemaMutation', 'auxiliary database files');
    });
});

it('resolves constant dynamic mutation calls and explicit constant targets without allowing unknown retargeting', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { private const string TABLE = "invoices"; public function run(Builder $query): void { $method = "insert"; $query->from(self::TABLE)->{$method}(["id" => 1]); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; final readonly class Bad { public function run(Builder $query): void { $method = "delete"; $query->from("invoices")->{$method}(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'Bad.php')
            ->and($process->getOutput())->not->toContain('Issue.php');
    });
});

it('accepts native Laravel public contracts, mutable values and extensible feature actions', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\DateTimeImmutable $date, public \\Carbon\\CarbonImmutable $carbon) {} }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Api/InvoiceId.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\DateTimeInterface $date, public \\Carbon\\Carbon $carbon, public \\ArrayObject $metadata) {} }');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; class Issue { public function __construct(private \\Illuminate\\Http\\Request $request) {} }');
        file_put_contents($project->root.'/app/Features/Billing/Api/NativeInvoice.php', '<?php declare(strict_types=1); namespace App\Features\Billing\Api; use App\Features\Billing\Models\Invoice; class NativeInvoice { public function __construct(public Invoice $invoice, public \\Illuminate\\Support\\Collection $items) {} }');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('fails closed on unknown durable resource dispatch and direct PDO execution while permitting reads', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; use Illuminate\\Contracts\\Cache\\Repository; use PDO; final readonly class Bad { public function run(Builder $query, Repository $cache, PDO $pdo, string $method): void { $query->from("invoices")->{$method}(); $cache->{$method}(); $pdo->exec("DELETE FROM invoices"); } }',
        'app/Features/Billing/Queries/Read.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; use Illuminate\\Contracts\\Cache\\Repository; final readonly class Read { public function run(Builder $query, Repository $cache): void { $query->from("invoices")->get(); $cache->get("key"); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Queries/Bad.php', 'app/Features/Billing/Queries/Read.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(3)
            ->and($process->getOutput())->toContain('Unresolved dynamic method', 'Direct PDO execution')
            ->and($process->getOutput())->not->toContain('Read.php');
    });
});

it('requires feature HTTP route registration in Routes and rejects deferred ungrouped registrations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; use Illuminate\\Support\\Facades\\Route; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule { public function boot(): void { parent::boot(); Route::middleware("web")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/", fn () => "ok"); }); } }',
        'app/Features/Billing/Routes/admin.php' => '<?php declare(strict_types=1); \\Route::get("/admin", fn () => "bad");',
        'app/Features/Billing/Routes/web.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("web")->prefix("billing")->name("billing.")->group(function (): void { register_later(function (): void { Route::get("/later", fn () => "bad"); }); });',
        'app/Features/Billing/Routes/api.php' => '<?php declare(strict_types=1); \\Route::middleware("web")->prefix("billing")->name("billing.")->group(function (): void { \\Route::get("/", fn () => "ok"); });',
    ]), function (Project $project): void {
        $errors = new Architecture($project)->check();
        expect($errors)->toHaveCount(3)
            ->and(implode("\n", $errors))->toContain('FeatureServiceProvider.php:1 [route-group]', 'admin.php:1 [route-group]', 'web.php:1 [route-group]');
    });
});

it('rejects conditional parent boot and disabled application model mass assignment', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule { public function boot(): void { if (false) { parent::boot(); } } }',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; protected $guarded = []; }',
    ]), function (Project $project): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain('begin with parent::boot()', 'mass-assignment protection');
    });
});

it('rejects duplicate JSON keys including escaped equivalents without confusing nested objects', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"table:\\u0069nvoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]}}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Duplicate JSON key table:invoices');
    });
    duneFixture(duneApp([
        'composer.lock' => '{"packages":[{"name":"first","extra":{"name":"nested"}},{"name":"second"}],"packages-dev":[]}',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/composer.json', '{"name":"example/app","autoload":{},"autoload":{"psr-4":{"App\\\\":"app/"}}}');
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Duplicate JSON key autoload');
    });
});

it('previews installer changes without writing and preserves custom CI steps after the gate', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"ci":["@custom"],"custom":"php verify.php"}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $original = file_get_contents($project->root.'/composer.json');
        expect($installer->changes())->toMatchArray(['composer.json' => 'update', '.dune/phpstan.neon' => 'create'])
            ->and(file_get_contents($project->root.'/composer.json'))->toBe($original)
            ->and(is_dir($project->root.'/.dune'))->toBeFalse();
        $installer->install();
        expect($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([])
            ->and($project->manifest()['scripts']['ci'])->toBe(['Composer\\Config::disableProcessTimeout', '@dune:ci', '@custom']);
        $manifest = $project->manifest();
        $manifest['scripts']['ci'] = ['@custom'];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect(implode("\n", $installer->drift()))->toContain('ci must begin with the process-timeout hook and @dune:ci');
    });
});

it('resolves named table arguments instead of trusting an alias in the first position', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { $query->from(as: "alias", table: "invoices")->delete(); $query->from(as: "invoices", table: "foreign")->delete(); $query->from("invoices", "alias")->delete(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'of table:foreign')
            ->and($process->getOutput())->not->toContain('of table:alias');
    });
});

it('exempts only canonical migration paths from ownership checks', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Database/Migrations/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions\\Database\\Migrations; use Illuminate\\Database\\Query\\Builder; final readonly class Bad { public function run(Builder $query): void { $query->from("invoices")->delete(); } }',
        'app/Features/Billing/Database/Migrations/2026_01_01_000000_create_invoices.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Support\\Facades\\Schema; return new class extends Migration { public function up(): void { Schema::dropIfExists("invoices"); } };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Database/Migrations/Bad.php', 'app/Features/Billing/Database/Migrations/2026_01_01_000000_create_invoices.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(1)
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'Bad.php')
            ->and($process->getOutput())->not->toContain('create_invoices.php');
    });
});

it('scans package bootstrap without generated cache and rejects private imports in package root files', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{}}',
        'packages/ledger/src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Features\\Ledger; final class FeatureModule implements \\Example\\Ledger\\Platform\\FeatureModule {}',
        'packages/ledger/config/ledger.php' => '<?php declare(strict_types=1); return \\Example\\Ledger\\Features\\Ledger\\FeatureModule::class;',
        'packages/ledger/bootstrap/providers.php' => '<?php declare(strict_types=1); return [\\Example\\Ledger\\Features\\Ledger\\FeatureModule::class];',
        'packages/ledger/bootstrap/cache/generated.php' => '<?php declare(strict_types=1); return [\\App\\Features\\Billing\\Actions\\Issue::class];',
    ]), function (Project $project): void {
        expect($project->paths())->toContain('packages/ledger/bootstrap')
            ->and($project->phpFiles('packages/ledger/bootstrap'))->toBe(['packages/ledger/bootstrap/providers.php']);
        $managed = new Installer($project)->managedFiles();
        expect($managed['.dune/rector.php'])->toContain('packages/ledger/bootstrap/cache/*')
            ->and($managed['.dune/pint.json'])->toContain('packages/ledger/bootstrap/cache');
        $errors = new Architecture($project)->check();
        expect($errors)->toHaveCount(2)
            ->and(implode("\n", $errors))->toContain('config/ledger.php:1 [feature-private]', 'bootstrap/providers.php:1 [feature-private]')
            ->and(implode("\n", $errors))->not->toContain('generated.php');
    });
});

it('requires static raw SQL templates with bound values and rejects obvious mutations through read APIs', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Read.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Query\\Builder; final readonly class Read { public function run(ConnectionInterface $db, Builder $query, int $id): void { $db->select("select * from invoices where id = ?", [$id]); $query->from("invoices")->whereRaw("id = ?", [$id])->get(); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Query\\Builder; final readonly class Bad { /** @param literal-string $fragment */ public function run(ConnectionInterface $db, Builder $query, string $input, string $fragment): void { $db->select("select * from invoices where id = ".$input); $query->whereRaw($fragment)->get(); $db->select("/* read? */ DELETE FROM invoices RETURNING id"); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Queries/Read.php', 'app/Features/Billing/Queries/Bad.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(3)
            ->and($process->getOutput())->toContain('architecture.rawSql', 'architecture.writeOwner', 'Raw SQL select()', 'Raw SQL whereraw()', 'Do not disguise a SQL mutation')
            ->and($process->getOutput())->not->toContain('Read.php');
    });
});

it('rejects durable method callable captures and resolves dynamic class-string receivers', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Read.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; final readonly class Read { public function run(Builder $query): void { ($query->from("invoices")->get(...))(); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Database\\Query\\Builder; use Illuminate\\Support\\Facades\\DB; final readonly class Bad { public function run(Builder $query): void { ($query->from("invoices")->delete(...))(); $db = DB::class; $db::delete("delete from invoices"); ($db::delete(...))("delete from invoices"); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Queries/Read.php', 'app/Features/Billing/Queries/Bad.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(3)
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'first-class callables', 'Unregistered durable mutation')
            ->and($process->getOutput())->not->toContain('Read.php');
    });
});

it('resolves variable-held durable callables and recognized generic invokers without rejecting ordinary callbacks', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Queries/Formatter.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Queries; final readonly class Formatter { public function setTablePrefix(string $value): string { return $value; } public function save(string $value): string { return $value; } }',
        'app/Features/Billing/Queries/SafeCallbacks.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use App\Features\Billing\Models\Invoice;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
final readonly class SafeCallbacks {
    public function run(Connection $db, Formatter $formatter, Invoice $invoice): void {
        $callback = [$formatter, 'setTablePrefix'];
        $callback('a');
        call_user_func($callback, 'b');
        array_map($callback, ['a']);
        tap('a', $callback);
        collect(['a'])->each($callback);
        array_map([$formatter, 'save'], ['a']);
        $lengths = array_map('strlen', ['a']);
        unset($lengths);
        collect(['a'])->each(static fn (string $value): int => strlen($value));
        call_user_func([$db, 'getTablePrefix']);
        $models = array_map([$invoice, 'append'], ['foo']);
        $builders = array_map([DB::class, 'table'], ['invoices']);
        $query = call_user_func([Invoice::class, 'query']);
        $tables = call_user_func([$db, 'table'], 'invoices');
        unset($models, $builders, $query, $tables);
        $tuple = [$db, 'setTablePrefix'];
        unset($tuple);
    }
}
PHP,
        'app/Features/Billing/Queries/Indirect.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use Closure;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
final readonly class Indirect {
    public function run(Connection $db, Store $store): void {
        $prefix = [$db, 'setTablePrefix'];
        call_user_func($prefix, 'other_');
        call_user_func_array($prefix, ['other_']);
        $prefix('other_');
        Closure::fromCallable($prefix);
        array_map($prefix, ['other_']);
        tap('other_', $prefix);
        collect(['other_'])->each($prefix);
        collect(['other_'])->map($prefix);
        $raw = [DB::class, 'statement'];
        call_user_func($raw, 'DELETE FROM invoices');
        $flush = [$store, 'flush'];
        $flush();
        $invoke = 'call_user_func';
        $invoke($prefix, 'other_');
        array_map(callback: [$db, 'setTablePrefix'], array: ['other_']);
        $args = [['other_']];
        array_map($prefix, ...$args);
        $static = DB::class.'::statement';
        $static('DELETE FROM invoices');
        $empty = [];
        Closure::fromCallable($prefix, ...$empty);
        collect(['other_'])->each($prefix, ...$empty);
        collect(['other_'])->reduce($prefix, ...$empty);
        tap(...['other_'], callback: $prefix);
        array_filter(...[['other_']], callback: $prefix);
        array_any(['other_'], $prefix);
        array_all(['other_'], $prefix);
        array_find(['other_'], $prefix);
        array_find_key(['other_'], $prefix);
        forward_static_call([DB::class, 'statement'], 'DELETE FROM invoices');
        forward_static_call_array([DB::class, 'statement'], ['DELETE FROM invoices']);
        collect(['other_'])->transform($prefix);
        collect(['other_'])->pipe($prefix);
    }
    public function branch(Connection $db, Formatter $formatter, bool $flag): void {
        $callback = $flag ? [$db, 'setTablePrefix'] : [$formatter, 'setTablePrefix'];
        $callback('other_');
    }
    public function finiteMethod(Connection $db, bool $flag): void {
        $method = $flag ? 'setTablePrefix' : 'getTablePrefix';
        call_user_func([$db, $method], 'other_');
    }
    public function finiteMixed(mixed $db, bool $flag): void {
        $method = $flag ? 'setTablePrefix' : 'getTablePrefix';
        $db->$method('other_');
    }
    /**
     * @param array{0: Connection, 1: 'setTablePrefix', 2?: string} $callback
     */
    public function optional(array $callback): void {
        call_user_func($callback, 'other_');
    }
    public function optionalBranch(Connection $db, bool $flag): void {
        $callback = [$db, 'setTablePrefix'];
        if ($flag) {
            $callback[] = 'extra';
        }
        call_user_func($callback, 'other_');
    }
    public function unresolved(mixed $db, string $method): void {
        $db->$method();
    }
    public function nullableDomain(?Formatter $formatter): void {
        call_user_func([$formatter, 'setTablePrefix'], 'other_');
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Models/Invoice.php', 'app/Features/Billing/Queries/Formatter.php', 'app/Features/Billing/Queries/SafeCallbacks.php', 'app/Features/Billing/Queries/Indirect.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        $messages = $files[$project->root.'/app/Features/Billing/Queries/Indirect.php']['messages'] ?? [];
        $ownership = array_values(array_filter($messages, static fn (array $message): bool => ($message['identifier'] ?? null) === 'architecture.writeOwner'));
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['errors'])->toBe([])
            ->and($files[$project->root.'/app/Features/Billing/Queries/SafeCallbacks.php']['messages'] ?? [])->toBe([])
            ->and(array_column($ownership, 'line'))->toBe([11, 12, 13, 14, 15, 16, 17, 18, 20, 22, 24, 25, 27, 29, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 47, 51, 55, 61, 68], $process->getOutput())
            ->and(implode("\n", array_column($ownership, 'message')))->toContain('dynamic callables');
    });
});

it('recognizes Capsule forwarding and the supported native Laravel prefix API', function (): void {
    $autoload = dirname(__DIR__).'/vendor/autoload.php';
    $probe = new Process([PHP_BINARY, '-r', <<<'PHP'
require $argv[1];
$capsule = new \Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'initial_']);
$capsule->setAsGlobal();
\Illuminate\Database\Capsule\Manager::setTablePrefix('changed_');
$connection = \Illuminate\Database\Capsule\Manager::connection();
if ($connection->getTablePrefix() !== 'changed_' || ! method_exists($connection, 'withoutTablePrefix') || method_exists($connection, 'withTablePrefix') || method_exists($connection->getQueryGrammar(), 'withTablePrefix')) {
    exit(1);
}
PHP, $autoload]);
    $probe->mustRun();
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
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'database/migrations/2026_01_01_000000_capsule.php', 'database/migrations/2026_01_01_000001_capsule_forward.php', 'app/Features/Billing/Queries/CapsuleCalls.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Queries/CapsuleCalls.php']['messages'] ?? [];
        $ownership = array_values(array_filter($messages, static fn (array $message): bool => ($message['identifier'] ?? null) === 'architecture.writeOwner'));
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['errors'])->toBe([])
            ->and(array_column($ownership, 'line'))->toBe([8, 9, 10, 12])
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

it('requires Actions to inject concrete dependencies rather than the Laravel or PSR container', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Contracts\\Container\\Container; final readonly class Issue { public function __construct(private Container $container) {} }',
        'app/Features/Billing/Actions/Other.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Psr\\Container\\ContainerInterface; final readonly class Other { public function __construct(private ContainerInterface $container) {} }',
        'app/Features/Billing/Actions/FindService.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Foundation\\Application; final readonly class FindService { public function __construct(private Application $app) {} }',
        'app/Features/Billing/Actions/Valid.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Api\\InvoiceId; final readonly class Valid { public function __construct(private InvoiceId $id) {} }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('Issue.php:1 [banned-footgun]', 'Other.php:1 [banned-footgun]', 'FindService.php:1 [banned-footgun]', 'not a service container')
            ->and($errors)->not->toContain('Valid.php');
    });
});

it('generates PostgreSQL 19 CI only for Laravel and Testbench projects', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $installer = new Installer($project);
        expect($installer->managedFiles()['.github/workflows/dune.yml'])->not->toContain('postgres:19');
        file_put_contents($project->root.'/artisan', '<?php declare(strict_types=1);');
        $workflow = $installer->managedFiles()['.github/workflows/dune.yml'];
        expect($workflow)->toContain('php vendor/bin/dune ci:prepare', 'DUNE_POSTGRES_CONTAINER: ${{ job.services.postgres.id }}', 'DUNE_TEST_PROCESSES: ${{ vars.DUNE_TEST_PROCESSES', 'image: postgres:19', 'DB_CONNECTION: pgsql', 'extensions: pdo_pgsql', 'SHOW server_version_num', '!== 19', "php-version: '8.6'", 'php vendor/bin/dune doctor', 'run: composer ci', 'Generate disposable application key', "DB_DATABASE: 'dune'")
            ->and($workflow)->not->toContain('postgres:18');
        expect(strpos($workflow, 'php vendor/bin/dune ci:prepare'))->toBeLessThan(strpos($workflow, 'php vendor/bin/dune doctor'))
            ->and(strpos($workflow, 'php vendor/bin/dune doctor'))->toBeLessThan(strpos($workflow, 'run: composer ci'));
        file_put_contents($project->root.'/phpunit.xml', '<phpunit><php><env name="DB_DATABASE" value="ilmu360_test" force="true"/></php></phpunit>');
        $workflow = $installer->managedFiles()['.github/workflows/dune.yml'];
        expect($workflow)->toContain("DB_DATABASE: 'ilmu360_test'", "POSTGRES_DB: 'ilmu360_test'", 'pg_isready -U dune -d ilmu360_test');
    });
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"require-dev":{"orchestra/testbench":"^11.0"}}',
    ]), function (Project $project): void {
        expect(new Installer($project)->managedFiles()['.github/workflows/dune.yml'])->toContain('image: postgres:19', 'Verify PostgreSQL major version');
    });
});

it('keeps external execution inside Host even in root application code', function (): void {
    duneFixture(duneApp([
        'app/Services/Send.php' => '<?php declare(strict_types=1); namespace App\\Services; use Illuminate\\Support\\Facades\\Http; final class Send { public function run(): void { Http::get("https://example.com"); shell_exec("example"); } }',
        'app/Providers/Provider.php' => '<?php declare(strict_types=1); namespace App\\Providers; use GuzzleHttp\\Client; final class Provider { public function client(): Client { return new Client; } }',
        'app/Drivers/Legacy.php' => '<?php declare(strict_types=1); namespace App\\Drivers; use Illuminate\\Support\\Facades\\Http; final class Legacy { public function run(): void { Http::get("https://example.com"); } }',
        'app/Host/Remote/Client.php' => '<?php declare(strict_types=1); namespace App\\Host\\Remote; use Illuminate\\Support\\Facades\\Http; final class Client { public function run(): void { Http::get("https://example.com"); } }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('Services/Send.php:1 [layer-direction]', 'Providers/Provider.php:1 [layer-direction]', 'Drivers/Legacy.php:1 [layer-direction]', 'native process or network execution')
            ->and($errors)->not->toContain('Host/Remote/Client.php');
    });
});

it('limits env access to canonical configuration and rejects unguarded root or abstract models', function (): void {
    duneFixture(duneApp([
        'config/app.php' => '<?php declare(strict_types=1); return ["name" => env("APP_NAME")];',
        'app/Support/config/Values.php' => '<?php declare(strict_types=1); namespace App\\Support\\config; final class Values { public function get(): mixed { return env("APP_NAME"); } }',
        'app/Models/Base.php' => '<?php declare(strict_types=1); namespace App\\Models; use Illuminate\\Database\\Eloquent\\Model; abstract class Base extends Model { protected $guarded = []; }',
        'app/Features/Billing/Models/Base.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; abstract class Base extends \\Illuminate\\Database\\Eloquent\\Model { protected $guarded = []; }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('Support/config/Values.php:1 [banned-footgun]', 'app/Models/Base.php:1 [banned-footgun]', 'Billing/Models/Base.php:1 [banned-footgun]')
            ->and($errors)->not->toContain('config/app.php');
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

it('removes redundant full Pest aliases without dropping filtered runs or custom steps', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"test":["@test:pest","@nested","@filtered","@wrapper","@custom","@cycle-a"],"test:pest":"pest --parallel --no-tia","nested":["@test:pest"],"filtered":"./pest --parallel --exclude-group=real-driver","wrapper":"./pest --parallel","custom":["pest","php verify.php"],"cycle-a":"@cycle-b","cycle-b":"@cycle-a"}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $scripts = $project->manifest()['scripts'];
        expect($scripts['test'])->toBe(['Composer\\Config::disableProcessTimeout', '@dune:check', '@dune:tests', '@filtered', '@wrapper', '@custom', '@cycle-a'])
            ->and($scripts['test:pest'])->toBe('pest --parallel --no-tia')
            ->and($scripts['custom'])->toBe(['pest', 'php verify.php'])
            ->and($installer->changes())->toBe([]);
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
        expect($before['.dune/phpstan.neon'])->toContain('../vendor/larastan/larastan/extension.neon')
            ->and($before['.dune/rector.php'])->toContain('bootstrap/cache/*');
        mkdir($project->root.'/bootstrap/cache');
        file_put_contents($project->root.'/bootstrap/cache/generated.php', '<?php return [];');
        expect($installer->managedFiles())->toBe($before);
        file_put_contents($project->root.'/vendor/phpstan/extension-installer/src/GeneratedConfig.php', '<?php declare(strict_types=1); namespace PHPStan\\ExtensionInstaller; final class GeneratedConfig { public const EXTENSIONS = ["larastan/larastan" => ["extra" => ["includes" => ["extension.neon"]]]]; }');
        expect($installer->managedFiles()['.dune/phpstan.neon'])->not->toContain('../vendor/larastan/larastan/extension.neon');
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

it('isolates package auxiliary runtime files from host application classes and global settings', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Thing {}',
        'packages/ledger/config/ledger.php' => '<?php declare(strict_types=1); return \\App\\Models\\User::class;',
        'packages/ledger/database/migrations/2026_01_01_000000_bad.php' => '<?php declare(strict_types=1); \\Illuminate\\Database\\Eloquent\\Model::unguard();',
        'packages/ledger/tests/HostTest.php' => '<?php declare(strict_types=1); use App\\Models\\User; it("uses a host fixture", function (): void {});',
        'config/app.php' => '<?php declare(strict_types=1); return \\App\\Models\\User::class;',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('packages/ledger/config/ledger.php:1 [package-host]', 'packages/ledger/database/migrations/2026_01_01_000000_bad.php:1 [package-host]')
            ->and($errors)->not->toContain('HostTest.php', 'config/app.php');
    });
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Library; final class Thing {}',
        'config/library.php' => '<?php declare(strict_types=1); return \\App\\Models\\User::class;',
    ], function (Project $project): void {
        expect(implode("\n", new Architecture($project)->check()))->toContain('config/library.php:1 [package-host]');
    });
});

it('resolves the most specific package namespace and keeps concrete adapters behind contracts', function (): void {
    duneFixture(duneApp([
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
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('Actions/Issue.php:1 [layer-direction]', 'Platform/Registry.php:1 [layer-direction]')
            ->and($errors)->not->toContain('InvoiceId.php', 'AppServiceProvider.php');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue { public function __construct(private \\Example\\Ledger\\Contracts\\Gateway $gateway) {} }');
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->not->toContain('Actions/Issue.php');
    });
});

it('preserves project-owned architecture scripts without generating an unnamespaced alias', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"scripts":{"arch:check":["@arch:boundaries","@arch:writes"],"arch:boundaries":"@php tools/architecture-check.php","arch:writes":"phpstan analyse -c tools/architecture-phpstan.neon","test":["pest","@arch:check"]}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $scripts = $project->manifest()['scripts'];
        expect($scripts['arch:check'])->toBe(['@arch:boundaries', '@arch:writes'])
            ->and($scripts['arch:boundaries'])->toBe('@php tools/architecture-check.php')
            ->and($scripts['test'])->toBe(['Composer\\Config::disableProcessTimeout', '@dune:check', '@dune:tests', '@arch:check'])
            ->and($installer->managedScripts())->not->toHaveKey('arch:check')
            ->and($installer->drift())->toBe([]);
    });
});

it('discovers canonical Larastan configuration directories without importing consumer PHPStan configuration', function (): void {
    duneFixture(duneApp([
        'artisan' => '<?php declare(strict_types=1);',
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
            ->toContain('level: 8', 'identifier: missingType.generics', OwnershipRule::class)
            ->not->toContain('level: 0', '#.*#', 'app/Support/Config', '../phpstan.neon');
        $installer->install();
        expect($installer->drift())->toBe([]);
        mkdir($project->root.'/app/Features/Billing/Config/nested');
        expect($installer->drift())->toBe([]);
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Config/billing.php', '<?php declare(strict_types=1); return ["name" => env("BILLING_NAME")];');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('rejects raw SQL schema mutations and opaque durable calls outside migrations including auxiliary files', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Actions; use Illuminate\\Database\\ConnectionInterface; final readonly class Write { public function run(ConnectionInterface $db): void { $db->statement("/* setup */ CREATE TYPE state AS ENUM (\'active\')"); $db->unprepared("ALTER TABLE invoices ADD COLUMN state text"); $db->select("DROP TABLE invoices"); $db->select("SELECT 1"); } }',
        'database/seeders/BadSeeder.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Schema\\Builder; function seed_schema(ConnectionInterface $db, Builder $schema, string $method): void { $db->statement("COMMENT ON TABLE invoices IS NULL"); $schema->{$method}("invoices"); }',
        'database/migrations/2026_01_01_000000_create_state.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Support\\Facades\\DB; return new class extends Migration { public function up(): void { DB::statement("CREATE TYPE state AS ENUM (\'active\')"); } };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'packages/ledger/src/Actions/Write.php', 'database/seeders/BadSeeder.php', 'database/migrations/2026_01_01_000000_create_state.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(5)
            ->and($process->getOutput())->toContain('architecture.schemaMutation', 'Raw SQL schema mutations', 'Unresolved dynamic method')
            ->and($process->getOutput())->not->toContain('create_state.php');
    });
});

it('permits consumer scalar typing choices while inspecting auxiliary production files', function (): void {
    duneFixture(duneApp([
        'config/bad.php' => '<?php return [];',
        'routes/web.php' => '<?php declare(strict_types=1); dd("debug");',
        'bootstrap/app.php' => '<?php dump("debug");',
        'database/migrations/2026_01_01_000000_create_invoices.php' => '<?php return null;',
        'app/Features/Billing/Database/Migrations/2026_01_01_000000_create_lines.php' => '<?php return null;',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Ledger.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Ledger {}',
        'packages/ledger/config/bad.php' => '<?php return [];',
        'tests/ExampleTest.php' => '<?php it("a fixture", function (): void {});',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('routes/web.php:1 [banned-footgun]', 'bootstrap/app.php:1 [banned-footgun]')
            ->not->toContain('ExampleTest.php', 'Ledger.php', 'config/bad.php', 'create_invoices.php', 'create_lines.php');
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

it('rejects explicitly empty or invalid route group attributes while retaining dynamic values', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/empty.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware([])->prefix("billing")->name("billing.")->group(function (): void { Route::get("/", fn () => "bad"); });',
        'app/Features/Billing/Routes/invalid.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::group(["middleware" => null, "prefix" => "/", "as" => false], function (): void { Route::get("/", fn () => "bad"); });',
        'app/Features/Billing/Routes/nested.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("web")->prefix("billing")->name("billing.")->group(function (): void { Route::name(" ")->group(function (): void { Route::get("/", fn () => "bad"); }); });',
        'app/Features/Billing/Routes/dynamic.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(config("billing.middleware"))->prefix("billing")->name("billing.")->group(function (): void { Route::get("/", fn () => "ok"); });',
        'app/Features/Billing/Routes/root.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("web")->prefix("/")->name("billing.")->group(function (): void { Route::get("/", fn () => "ok"); });',
        'app/Features/Billing/Routes/blank.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("web")->prefix(" ")->name("billing.")->group(function (): void { Route::get("/", fn () => "bad"); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain('empty.php:1 [route-group]', 'invalid.php:1 [route-group]', 'nested.php:1 [route-group]', 'blank.php:1 [route-group]')
            ->not->toContain('dynamic.php', 'root.php');
    });
});

it('includes Dune evaluation and executable tooling in quality paths without expanding consumer production paths', function (): void {
    duneFixture(duneApp(['tools/evaluation/run.php' => '<?php declare(strict_types=1);', 'bin/dune' => '<?php declare(strict_types=1);', 'bin/test-discovery.php' => '<?php declare(strict_types=1);']), function (Project $project): void {
        expect($project->qualityPaths())->not->toContain('tools/evaluation', 'bin', 'bin/dune');
        $manifest = $project->manifest();
        $manifest['name'] = 'aiarmada/dune';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($project->qualityPaths())->toContain('tools/evaluation', 'bin', 'bin/dune')
            ->and($project->paths())->not->toContain('tools/evaluation', 'bin', 'bin/dune')
            ->and(new Installer($project)->managedFiles()['.dune/rector.php'])->toContain('/../tools/evaluation', '/../bin', '/../bin/dune');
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

it('preserves JSON object and array shapes when installing Composer scripts', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"require-dev":{},"extra":{"empty":{},"list":[{},[]]},"config":{"platform":{}},"scripts":{}}',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $manifest = $project->manifestObject();
        expect($manifest->{'require-dev'})->toBeInstanceOf(stdClass::class)
            ->and($manifest->extra->empty)->toBeInstanceOf(stdClass::class)
            ->and($manifest->extra->list[0])->toBeInstanceOf(stdClass::class)
            ->and($manifest->extra->list[1])->toBe([])
            ->and($manifest->config->platform)->toBeInstanceOf(stdClass::class)
            ->and($installer->drift())->toBe([]);
        expect(fn () => JsonDocument::decodeObject('{"extra":{"a":{},"a":[]}}', 'duplicate.json'))->toThrow(RuntimeException::class, 'Duplicate JSON key');
    });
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
        expect($errors)->not->toContain('[banned-footgun]');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue { /** @throws \\RuntimeException @phpstan-ignore-next-line */ public function handle(): void { env("BILLING_ENABLED"); } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[no-suppression]', '[banned-footgun]');
    });
});

it('deduplicates repository CI triggers without changing consumer branch coverage', function (): void {
    $events = <<<'YAML'
on:
  push:
    branches: [main]
  pull_request:
  workflow_dispatch:
YAML;
    duneFixture(duneApp(), function (Project $project) use ($events): void {
        $installer = new Installer($project);
        $consumer = $installer->managedFiles()['.github/workflows/dune.yml'];
        expect($consumer)->toStartWith("name: Dune\non: [push, pull_request]\npermissions:\n")
            ->not->toContain('workflow_dispatch:', 'macos:', 'cancel-in-progress:');

        $manifest = $project->manifest();
        $manifest['name'] = 'aiarmada/dune';
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $repository = $installer->managedFiles()['.github/workflows/dune.yml'];
        expect($repository)->toStartWith("name: Dune\n".$events."\npermissions:\n")
            ->toContain("  macos:\n    runs-on: macos-latest", 'tests/PlatformPathSafetyTest.php', 'run: composer ci')
            ->not->toContain('cancel-in-progress:', 'max-parallel:');
    });

    $root = dirname(__DIR__);
    $generated = new Installer(new Project($root))->managedFiles()['.github/workflows/dune.yml'];
    expect(file_get_contents($root.'/.github/workflows/dune.yml'))->toBe($generated);
    foreach (['dune.yml', 'consumer.yml', 'evaluation-smoke.yml'] as $workflow) {
        $contents = (string) file_get_contents($root.'/.github/workflows/'.$workflow);
        expect($contents)->toContain("\n".$events."\npermissions:\n")
            ->not->toContain('cancel-in-progress:', 'max-parallel:');
    }
});

it('generates shallow event checkout with credentials disabled', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $workflow = new Installer($project)->managedFiles()['.github/workflows/dune.yml'];
        expect($workflow)->toContain(
            'timeout-minutes: 20',
            "uses: actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6\n        with:\n          persist-credentials: false",
            'uses: shivammathur/setup-php@eb7c497e18156a6bbabfef1d3a82760b9eda3962 # v2',
        )
            ->not->toContain('head.repo.full_name', 'head.ref', 'fetch-depth: 0', 'git checkout --detach');
    });
});

it('keeps read-through cache and unresolved pivot mutations subject to resource ownership', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"table:invoice_tags":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"store:billing":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]}}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Support\\Facades\\Cache; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { Cache::store("billing")->remember("key", 60, static fn (): int => 1); $query->from("invoice_tags")->insert(["invoice_id" => 1, "tag_id" => 2]); } }',
        'app/Features/Billing/Queries/Bad.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Support\\Facades\\Cache; use Illuminate\\Contracts\\Cache\\Repository; final readonly class Bad { public function run(Repository $cache): void { $cache->remember("key", 60, static fn (): int => 1); $cache->rememberForever("key", static fn (): int => 1); Cache::store("billing")->put("key", 1); } }',
        'app/Features/Billing/Persistence/Pivot.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Persistence; use Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany; final readonly class Pivot { public function run(BelongsToMany $relation): void { $relation->sync([1, 2]); } }',
    ]), function (Project $project): void {
        $manifest = $project->manifest('app/Features/Billing/feature.json');
        $manifest['owns']['table:invoices'][] = 'App\\Features\\Billing\\Persistence\\Pivot';
        file_put_contents($project->root.'/app/Features/Billing/feature.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'app/Features/Billing/Queries/Bad.php', 'app/Features/Billing/Persistence/Pivot.php'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['totals']['file_errors'])->toBe(4)
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'Bad.php', 'Pivot.php')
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
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\{Invoice,InheritedInvoice,TraitInvoice,SetterInvoice}; final readonly class Issue { public function run(Invoice $valid, InheritedInvoice $inherited, TraitInvoice $trait, SetterInvoice $setter): void { $valid->save(); $inherited->save(); $trait->save(); $setter->save(); } }',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and(array_column($messages, 'identifier'))->toBe(['architecture.writeOwner', 'architecture.writeOwner', 'architecture.writeOwner']);
    });
});

it('requires auxiliary database files to delegate recognized writes and transactions without blocking owned actions or migrations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class Issue { public function run(Builder $query): void { $query->from("invoices")->insert(["id" => 1]); } }',
        'database/seeders/GoodSeeder.php' => '<?php declare(strict_types=1); use App\\Features\\Billing\\Actions\\Issue; use Illuminate\\Database\\Query\\Builder; function seed_owned(Issue $issue, Builder $query): void { $issue->run($query); }',
        'database/seeders/BadSeeder.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\ConnectionInterface; use Illuminate\\Database\\Query\\Builder; function seed_direct(ConnectionInterface $db, Builder $query): void { $query->from("invoices")->insert(["id" => 1]); $db->transaction(static fn (): int => 1); }',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Actions/Record.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Actions; final readonly class Record {}',
        'packages/ledger/database/factories/BadFactory.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Query\\Builder; function factory_direct(Builder $query): void { $query->from("invoices")->delete(); }',
        'database/migrations/2026_01_01_000000_seed_initial.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\Migrations\\Migration; use Illuminate\\Support\\Facades\\DB; return new class extends Migration { public function up(): void { DB::table("invoices")->insert(["id" => 1]); } };',
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'database', 'packages/ledger/database'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($process->isSuccessful())->toBeFalse()
            ->and($report['totals']['file_errors'])->toBe(3)
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'architecture.transactionOwner', 'BadSeeder.php', 'BadFactory.php')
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
            ->and($project->sources())->toHaveCount(1)
            ->and(new Installer($project)->managedFiles()['.github/workflows/dune.yml'])->toContain('postgres:19')
            ->not->toContain('Generate disposable application key');
        unlink($project->root.'/artisan');
        symlink('untrusted.php', $project->root.'/artisan');
        expect(fn () => $project->isLaravelApplication())->toThrow(RuntimeException::class, 'Unsupported artisan symlink');
    });
});

it('supports externally orchestrated CI without modifying consumer workflows', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"ci":"external"}}}',
        '.github/workflows/quality.yml' => 'consumer-owned',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect($installer->managedFiles())->not->toHaveKey('.github/workflows/dune.yml');
        $installer->install();
        expect($installer->drift())->toBe([])
            ->and(file_get_contents($project->root.'/.github/workflows/quality.yml'))->toBe('consumer-owned')
            ->and(is_file($project->root.'/.github/workflows/dune.yml'))->toBeFalse();
        file_put_contents($project->root.'/.github/workflows/dune.yml', 'obsolete');
        expect(fn () => $installer->managedFiles())->toThrow(RuntimeException::class, 'External CI mode');
    });
});

it('previews and generates canonical runtime files without overwriting consumer code', function (): void {
    duneFixture(duneApp(['artisan' => '<?php declare(strict_types=1);']), function (Project $project): void {
        $scaffolder = new Scaffolder($project);
        $platform = $scaffolder->platform('app');
        expect($scaffolder->plan($platform, false))->toHaveCount(7)
            ->and(is_dir($project->root.'/app/Platform'))->toBeFalse();
        expect($scaffolder->plan($platform, true))->toHaveCount(7)
            ->and($scaffolder->plan($platform, true))->toBe([]);
        $feature = $scaffolder->feature('app', 'Shipping');
        expect($scaffolder->plan($feature, true))->toHaveCount(2)
            ->and(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Platform/FeatureCatalog.php', 'consumer content');
        expect(fn () => $scaffolder->plan($platform, true))->toThrow(RuntimeException::class, 'Scaffold collision')
            ->and(file_get_contents($project->root.'/app/Platform/FeatureCatalog.php'))->toBe('consumer content');
        expect($scaffolder->plan($platform, false, true))->toBe(['app/Platform/FeatureCatalog.php' => 'replace'])
            ->and(file_get_contents($project->root.'/app/Platform/FeatureCatalog.php'))->toBe('consumer content');
        expect($scaffolder->plan($platform, true, true))->toBe(['app/Platform/FeatureCatalog.php' => 'replace'])
            ->and($scaffolder->plan($platform, false, true))->toBe([])
            ->and(file_get_contents($project->root.'/app/Features/Shipping/feature.json'))->toBe($feature['app/Features/Shipping/feature.json']);
    });
});

it('requires finite manifest-owned configurable table targets in modular packages', function (): void {
    $files = [
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{"table:entries":["Example\\\\Library\\\\Features\\\\Ledger\\\\Actions\\\\Write"],"table:custom_entries":["Example\\\\Library\\\\Features\\\\Ledger\\\\Actions\\\\Write"]}}',
        'src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger; final class FeatureModule implements \Example\Library\Platform\FeatureModule {}',
        'src/Features/Ledger/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Actions; final readonly class Write {}',
        'src/Features/Ledger/Models/Entry.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return match(config("ledger.table", "entries")) { "entries" => "entries", "custom_entries" => "custom_entries", default => throw new \RuntimeException("Undeclared table") }; } }',
    ];
    duneFixture($files, function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        $file = $project->root.'/src/Features/Ledger/Models/Entry.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry extends \Illuminate\Database\Eloquent\Model { protected $table = "entries"; public function setTable($table) { return $this; } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
        file_put_contents($file, $original);
        file_put_contents($file, str_replace('"custom_entries" => "custom_entries"', '"custom_entries" => "foreign_entries"', (string) file_get_contents($file)));
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
        file_put_contents($file, '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return config("ledger.table", "entries"); } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
        file_put_contents($file, '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return config("ledger.prefix", "")."entries"; } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
    });
});

it('scans an explicitly configured nested Laravel host alongside monorepo packages', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/monorepo","extra":{"dune":{"application":"host","ci":"external"}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\Ledger; final class Thing {}',
        'host/composer.json' => '{"name":"example/host","autoload":{"psr-4":{"App\\\\":"app/","Database\\\\Factories\\\\":"database/factories/"}}}',
        'host/artisan' => '<?php declare(strict_types=1);',
        'host/app/Platform/Thing.php' => '<?php declare(strict_types=1); namespace App\Platform; final class Thing {}',
        'host/config/example.php' => '<?php declare(strict_types=1); return ["name" => env("EXAMPLE")];',
        'host/bootstrap/cache/services.php' => '<?php return [];',
        'host/tests/HostTest.php' => '<?php declare(strict_types=1);',
    ], function (Project $project): void {
        expect($project->applicationDirectory())->toBe('host')
            ->and(array_column($project->sources(), 'path'))->toContain('host/app', 'packages/ledger/src')
            ->and($project->paths())->toContain('host/config', 'host/bootstrap', 'host/tests')
            ->and($project->phpFiles('host/bootstrap'))->toBe([])
            ->and(new Architecture($project)->check())->toBe([])
            ->and(new Installer($project)->managedFiles()['.dune/phpstan.neon'])->toContain('host/config');
        file_put_contents($project->root.'/host/config/example.php', '<?php return [];');
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('requires a configured model writer to own every possible physical table', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{"table:entries":["Example\\\\Library\\\\Features\\\\Ledger\\\\Actions\\\\Write"],"table:custom_entries":["Example\\\\Library\\\\Features\\\\Ledger\\\\Actions\\\\Write"]}}',
        'src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger; final class FeatureModule implements \Example\Library\Platform\FeatureModule {}',
        'src/Features/Ledger/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Actions; use Example\Library\Features\Ledger\Models\Entry; final readonly class Write { public function run(Entry $entry): void { $entry->save(); } }',
        'src/Features/Ledger/Actions/Other.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Actions; final readonly class Other {}',
        'src/Features/Ledger/Models/Entry.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry extends \Illuminate\Database\Eloquent\Model { public function getTable(): string { return match(config("ledger.table", "entries")) { "entries" => "entries", "custom_entries" => "custom_entries", default => throw new \RuntimeException("Undeclared table") }; } }',
    ], function (Project $project): void {
        new Installer($project)->install();
        $command = [PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'src/Features/Ledger/Actions/Write.php', 'src/Features/Ledger/Models/Entry.php'];
        $process = new Process($command, $project->root);
        $process->run();
        expect($process->getOutput())->not->toContain('architecture.writeOwner');
        $model = $project->root.'/src/Features/Ledger/Models/Entry.php';
        $original = (string) file_get_contents($model);
        file_put_contents($model, str_replace('final class Entry', 'use function Other\\config; final class Entry', $original));
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
        $process = new Process($command, $project->root);
        $process->run();
        expect($process->getOutput())->toContain('architecture.writeOwner');
        file_put_contents($model, $original);
        $manifest = $project->manifest('src/Features/Ledger/feature.json');
        $manifest['owns']['table:custom_entries'] = ['Example\\Library\\Features\\Ledger\\Actions\\Other'];
        file_put_contents($project->root.'/src/Features/Ledger/feature.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $process = new Process($command, $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'custom_entries');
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
        'composer.json' => '{"name":"example/monorepo","extra":{"dune":{"application":"host"}},"autoload":{"psr-4":{"Database\\\\Factories\\\\":"host/database/factories/","Database\\\\Seeders\\\\":"host/database/seeders"}}}',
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

it('resolves model inheritance, unguard receivers, global aliases, namespaced calls, external runtime boundaries and symmetric layer diagnostics', function (): void {
    duneFixture(duneApp([
        'app/Host/Gateway.php' => '<?php declare(strict_types=1); namespace App\Host; use Illuminate\Filesystem\Filesystem; final class Gateway { public function fs(Filesystem $fs): string { return (string) `ls`; } public function proc(\\Illuminate\\Process\\PendingProcess $p): void {} }',
        'app/Features/Billing/Models/CustomNonModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class CustomNonModel { public static function unguard(): void {} }',
        'app/Features/Billing/Models/InvoiceHelper.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class InvoiceHelper { public static function format(): string { return "ok"; } }',
        'app/Features/Billing/Models/Builders/InvoiceBuilder.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models\Builders; final class InvoiceBuilder extends \\Illuminate\\Database\\Eloquent\\Builder {}',
        'app/Features/Billing/Models/ExternalChild.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class ExternalChild extends \\Vendor\\Missing\\BaseModel {}',
        'app/Features/Billing/Persistence/CustomInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Persistence; final class CustomInvoice extends \\Illuminate\\Database\\Eloquent\\Model {}',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public static function resetGuard(): void { self::unguard(); } }',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\CustomNonModel;
use App\Features\Billing\Models\Invoice;
use App\Host\Gateway;
use Illuminate\Filesystem\Filesystem;
function resolve(string $x): string { return $x; }
/**
 * @phpstan-pure
 * @internal
 */
final readonly class Issue {
    /**
     * @inheritDoc
     * @phpstan-impure
     */
    public function run(Gateway $gateway, Filesystem $fs, \Illuminate\Process\PendingProcess $proc): void {
        resolve('namespaced-ok');
        CustomNonModel::unguard();
        Invoice::unguard();
        \Eloquent::unguard();
        \Http::get('https://example.com');
        $out = `uname`;
        unset($out);
    }
}
PHP,
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Drivers/DiskDriver.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Drivers; use Illuminate\Filesystem\Filesystem; final class DiskDriver { public function run(Filesystem $fs): string { return (string) `ls`; } }',
        'packages/ledger/src/Actions/HostMutate.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Actions; use App\Host\Gateway; final readonly class HostMutate { public function run(Gateway $g): void { \\Eloquent::unguard(); } }',
        'packages/quotes/composer.json' => '{"name":"example/quotes","autoload":{"psr-4":{"Example\\\\Quotes\\\\":"src/"}}}',
        'packages/quotes/src/Actions/UseDriver.php' => '<?php declare(strict_types=1); namespace Example\Quotes\Actions; use Example\Ledger\Drivers\DiskDriver; final readonly class UseDriver { public function run(DiskDriver $d): void {} }',
    ]), function (Project $project): void {
        $errors = new Architecture($project)->check();
        $joined = implode("\n", $errors);
        $issueHostErrors = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/Issue.php') && str_contains($line, 'App\Host\Gateway')));
        $pkgHostErrors = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/HostMutate.php') && str_contains($line, 'App\Host\Gateway')));
        expect($joined)->toContain(
            'Persistence/CustomInvoice.php:1 [model-table]',
            'Models/ExternalChild.php:1 [model-table]',
            'Models/Invoice.php:1 [banned-footgun]',
            'Actions/Issue.php:21 [banned-footgun]',
            'Actions/Issue.php:22 [banned-footgun]',
            'Actions/Issue.php:23 [layer-direction]',
            'Actions/Issue.php:24 [layer-direction]',
            'UseDriver.php:1 [layer-direction]',
            'Actions/HostMutate.php:1 [package-host]',
        )
            ->and($joined)->toContain('Filesystem', 'PendingProcess')
            ->and($joined)->not->toContain(
                'InvoiceHelper.php',
                'InvoiceBuilder.php',
                'CustomNonModel::unguard',
                'Actions/Issue.php:19',
                'App/Host/Gateway.php',
                'DiskDriver.php',
            )
            ->and($issueHostErrors)->toHaveCount(2)
            ->and(array_values(array_filter($issueHostErrors, static fn (string $line): bool => ! str_contains($line, '[layer-direction]'))))->toBe([])
            ->and(array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/Issue.php') && str_contains($line, '[feature-private]'))))->toBe([])
            ->and($pkgHostErrors)->toHaveCount(1)
            ->and($pkgHostErrors[0])->toContain('[package-host]');
    });
});

it('enforces Laravel array/fluent route keys, spread expansions, withoutMiddleware and all Route helpers', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/valid.php' => <<<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
Route::middleware('web')->prefix('a')->as('a.')->group(function (): void {
    Route::query('/q', fn () => 'ok');
    Route::addRoute(['GET'], '/add', fn () => 'ok');
    Route::softDeletableResources(['items' => 'ItemController']);
    Route::singletons(['profile' => 'ProfileController']);
    Route::apiSingletons(['settings' => 'SettingsController']);
    Route::get('/csrf-exempt', fn () => 'ok')->withoutMiddleware(VerifyCsrfToken::class);
});
Route::group(['middleware' => [...['web']], 'excluded_middleware' => [], 'prefix' => '/', 'as' => 'root.'], function (): void {
    Route::get('/home', fn () => 'ok');
});
Route::middleware(['web', 'auth'])->prefix('b')->name('b.')->group(function (): void {
    Route::get('/keep-web', fn () => 'ok')->withoutMiddleware('auth');
});
PHP,
        'app/Features/Billing/Routes/bad_name_key.php' => '<?php declare(strict_types=1); use Illuminate\Support\Facades\Route; Route::group(["middleware" => "web", "prefix" => "x", "name" => "x."], function (): void { Route::get("/", fn () => "bad"); });',
        'app/Features/Billing/Routes/bad_variadic.php' => '<?php declare(strict_types=1); use Illuminate\Support\Facades\Route; Route::middleware("web", "")->prefix("x")->name("x.")->group(function (): void { Route::get("/", fn () => "bad"); });',
        'app/Features/Billing/Routes/bad_spread.php' => '<?php declare(strict_types=1); use Illuminate\Support\Facades\Route; Route::middleware([...[]])->prefix("x")->name("x.")->group(function (): void { Route::get("/", fn () => "bad"); });',
        'app/Features/Billing/Routes/bad_strip_literal.php' => '<?php declare(strict_types=1); use Illuminate\Support\Facades\Route; Route::middleware("web")->prefix("x")->name("x.")->group(function (): void { Route::get("/", fn () => "bad")->withoutMiddleware("web"); });',
        'app/Features/Billing/Routes/bad_strip_class.php' => '<?php declare(strict_types=1); use Illuminate\Auth\Middleware\Authenticate; use Illuminate\Support\Facades\Route; Route::middleware([Authenticate::class])->prefix("x")->name("x.")->group(function (): void { Route::get("/", fn () => "bad")->withoutMiddleware(Authenticate::class); });',
        'app/Features/Billing/Routes/bad_excluded_array.php' => '<?php declare(strict_types=1); use Illuminate\Support\Facades\Route; Route::group(["middleware" => ["web"], "excluded_middleware" => ["web"], "prefix" => "x", "as" => "x."], function (): void { Route::get("/", fn () => "bad"); });',
        'app/Features/Billing/Routes/bad_ungrouped.php' => <<<'PHP'
<?php
declare(strict_types=1);
use Illuminate\Support\Facades\Route;
Route::query('/q', fn () => 'bad');
Route::addRoute(['GET'], '/add', fn () => 'bad');
Route::softDeletableResources(['a' => 'B']);
Route::singletons(['a' => 'B']);
Route::apiSingletons(['a' => 'B']);
PHP,
    ]), function (Project $project): void {
        $errors = new Architecture($project)->check();
        $joined = implode("\n", $errors);
        $ungrouped = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'bad_ungrouped.php') && str_contains($line, '[route-group]')));
        expect($joined)->not->toContain('valid.php')
            ->and($joined)->toContain(
                'bad_name_key.php:1 [route-group]',
                'bad_variadic.php:1 [route-group]',
                'bad_spread.php:1 [route-group]',
                'bad_strip_literal.php:1 [route-group]',
                'bad_strip_class.php:1 [route-group]',
                'bad_excluded_array.php:1 [route-group]',
            )
            ->and($ungrouped)->toHaveCount(5);
    });
});

it('rejects missing trailing PSR-4 slashes, non-PHP classmap files, unknown manifest keys and symlinked writers', function (): void {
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
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{},"unknownKey":true}',
    ]), function (Project $project): void {
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid feature manifest');
    });

    duneFixture(duneApp([
        'app/Features/Billing/Actions/Other.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; final readonly class Other {}',
    ]), function (Project $project): void {
        unlink($project->root.'/app/Features/Billing/Actions/Issue.php');
        symlink($project->root.'/app/Features/Billing/Actions/Other.php', $project->root.'/app/Features/Billing/Actions/Issue.php');
        expect(fn () => new Architecture($project)->check())->toThrow(RuntimeException::class, 'Invalid declared writer');
    });
});

it('generates Pint-clean scaffolds and isolates runtime FeatureCatalog cache and scanner checks', function (): void {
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
        $scaffolder->plan($scaffolder->platform('app/', true), true);
        $scaffolder->plan($scaffolder->feature('app/', 'Orders'), true);
        $scaffolder->plan($scaffolder->platform('packages/ledger/src/', false), true);
        $scaffolder->plan($scaffolder->platform('packages/zeta/src/', false), true);
        $scaffolder->plan($scaffolder->feature('packages/zeta/src/', 'Orders'), true);
        $scaffolder->plan($scaffolder->focusedPackage('packages/quotes/src/', 'Quotes'), true);

        expect(new Architecture($project)->check())->toBe([]);

        $pint = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/pint', '--test', '-v', '--config=.dune/pint.json'], $project->root);
        $pint->mustRun();

        $probe = <<<'PHP'
namespace Illuminate\Support {
    abstract class ServiceProvider {}
}
namespace Illuminate\Console {
    abstract class Command {
        public const int SUCCESS = 0;
        protected $signature = '';
        protected $description = '';
        public object $components;
        public function __construct() {
            $this->components = new class { public function info(string $m): void {} };
        }
    }
}
namespace Illuminate\Contracts\Foundation {
    interface Application {}
}
namespace {
    $root = $argv[1];
    function base_path(): string { global $root; return $root; }
    require_once $root.'/app/Platform/FeatureModule.php';
    require_once $root.'/app/Features/Orders/FeatureServiceProvider.php';
    require_once $root.'/app/Platform/CatalogScanner.php';
    require_once $root.'/app/Platform/FeatureCatalog.php';
    require_once $root.'/app/Platform/Console/CacheCommand.php';

    if (\App\Platform\FeatureCatalog::cachePath($root) !== $root.'/bootstrap/cache/platform.php') { exit(11); }
    $alt = $root.'/alt-platform.php';
    $_SERVER['APP_PLATFORM_CACHE'] = $alt;
    if (\App\Platform\FeatureCatalog::cachePath($root) !== $alt) { exit(12); }

    $cmd = new \App\Platform\Console\CacheCommand();
    $cmd->handle();
    if (!is_file($alt) || is_file($root.'/bootstrap/cache/platform.php')) { exit(13); }
    $altLoaded = \App\Platform\FeatureCatalog::load($root);
    file_put_contents($alt, "<?php return ['features' => ['Fake' => 'Features/Fake'], 'owners' => [], 'writes' => [], 'extensions' => []];\n");
    $alt2 = $root.'/alt2-platform.php';
    file_put_contents($alt2, "<?php return ['features' => ['Alt2' => 'Features/Alt2'], 'owners' => [], 'writes' => [], 'extensions' => []];\n");
    $_SERVER['APP_PLATFORM_CACHE'] = $alt2;
    $alt2Loaded = \App\Platform\FeatureCatalog::load($root);
    if ($altLoaded['features'] !== ['Orders' => 'Features/Orders'] || $alt2Loaded['features'] !== ['Alt2' => 'Features/Alt2']) { exit(14); }

    unset($_SERVER['APP_PLATFORM_CACHE']);
    \App\Platform\FeatureCatalog::flushMemory();
    $cmd->handle();
    if (!is_file($root.'/bootstrap/cache/platform.php')) { exit(15); }
    unlink($root.'/bootstrap/cache/platform.php');
    rmdir($root.'/bootstrap/cache');
    symlink($alt2, $root.'/bootstrap/cache');
    try {
        $cmd->handle();
        exit(16);
    } catch (\RuntimeException) {}

    $good = file_get_contents($root.'/app/Features/Orders/feature.json');
    file_put_contents($root.'/app/Features/Orders/feature.json', '{"schema":1,"schema":1,"name":"Orders","owns":{}}');
    try { \App\Platform\CatalogScanner::scan($root.'/app', 'App', 'FeatureServiceProvider'); exit(17); } catch (\RuntimeException) {}
    file_put_contents($root.'/app/Features/Orders/feature.json', '{"schema":1,"name":"Orders","owns":{},"unknown":1}');
    try { \App\Platform\CatalogScanner::scan($root.'/app', 'App', 'FeatureServiceProvider'); exit(18); } catch (\RuntimeException) {}
    file_put_contents($root.'/app/Features/Orders/feature.json', $good);
    file_put_contents($root.'/target.json', $good);
    unlink($root.'/app/Features/Orders/feature.json');
    symlink($root.'/target.json', $root.'/app/Features/Orders/feature.json');
    try { \App\Platform\CatalogScanner::scan($root.'/app', 'App', 'FeatureServiceProvider'); exit(19); } catch (\RuntimeException) {}
    unlink($root.'/app/Features/Orders/feature.json');
    file_put_contents($root.'/app/Features/Orders/feature.json', $good);

    $outside = sys_get_temp_dir().'/dune-ext-'.bin2hex(random_bytes(8));
    mkdir($outside.'/real/deep', 0775, true);
    file_put_contents($outside.'/real/deep/cache.php', "<?php return [];\n");
    symlink($outside.'/real', $outside.'/link');
    \App\Platform\FeatureCatalog::assertNoSymlink($outside.'/real/deep/cache.php', $root);
    try {
        \App\Platform\FeatureCatalog::assertNoSymlink($outside.'/link/deep/cache.php', $root);
        exit(20);
    } catch (\RuntimeException) {}
    unlink($outside.'/link');
    unlink($outside.'/real/deep/cache.php');
    rmdir($outside.'/real/deep');
    rmdir($outside.'/real');
    rmdir($outside);

    rename($root.'/app/Features', $root.'/app/FeatureStorage');
    symlink($root.'/app/FeatureStorage', $root.'/app/Features');
    try {
        \App\Platform\CatalogScanner::scan($root.'/app', 'App', 'FeatureServiceProvider');
        exit(21);
    } catch (\RuntimeException) {}
    unlink($root.'/app/Features');
    rename($root.'/app/FeatureStorage', $root.'/app/Features');

    $symlinkParent = sys_get_temp_dir().'/dune-root-'.bin2hex(random_bytes(8));
    mkdir($symlinkParent, 0775, true);
    $symlinkedRoot = $symlinkParent.'/release';
    symlink($root, $symlinkedRoot);
    try {
        \App\Platform\FeatureCatalog::assertNoSymlink($symlinkedRoot.'/bootstrap/cache/platform.php', $symlinkedRoot);
        exit(22);
    } catch (\RuntimeException) {}
    unlink($symlinkedRoot);
    rmdir($symlinkParent);

    if (DIRECTORY_SEPARATOR === '/') {
        $slashOutside = sys_get_temp_dir().'/dune-slash-'.bin2hex(random_bytes(8));
        mkdir($slashOutside.'/real', 0775, true);
        file_put_contents($slashOutside.'/real/cache.php', "<?php return [];\n");
        $backslashLink = $slashOutside.'/foo\\bar';
        symlink($slashOutside.'/real', $backslashLink);
        try {
            \App\Platform\FeatureCatalog::assertNoSymlink($backslashLink.'/cache.php', $root);
            exit(23);
        } catch (\RuntimeException) {}
        unlink($backslashLink);
        unlink($slashOutside.'/real/cache.php');
        rmdir($slashOutside.'/real');
        rmdir($slashOutside);
    }
    exit(0);
}
PHP;
        $runProbe = new Process([PHP_BINARY, '-r', $probe, $project->root], $project->root);
        $runProbe->mustRun();
    });
});

it('rejects unsafe SQL fragments, modifying CTEs, REPLACE and stacked statements while allowing read locks', function (): void {
    expect(SqlSafety::isProvablyReadOnly('SELECT * FROM invoices FOR UPDATE'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('SELECT * FROM invoices FOR NO KEY UPDATE'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('SELECT replace(?, ?, ?)'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('WITH active AS (SELECT id FROM invoices) SELECT * FROM active'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly("SELECT 'a; DELETE FROM invoices' /* ; DROP TABLE invoices */"))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('WITH deleted AS (DELETE FROM invoices RETURNING id) SELECT * FROM deleted'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('WITH upd AS (UPDATE invoices SET total = 0 RETURNING id) SELECT * FROM upd'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('WITH ins AS (INSERT INTO invoices VALUES (1)) SELECT * FROM ins'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('REPLACE INTO invoices VALUES (1)'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('SELECT 1; DELETE FROM invoices'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('EXPLAIN ANALYZE DELETE FROM invoices'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('/* unclosed'))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly("SELECT 'unclosed"))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly(''))->toBeFalse();
});

it('pins COMPOSER and clears COMPOSER_SKIP_SCRIPTS during Runner ci execution', function (): void {
    duneFixture(duneApp(['artisan' => '<?php declare(strict_types=1);']), function (Project $project): void {
        new Installer($project)->install();
        $executor = new class implements ProcessExecutor
        {
            /** @var list<array{command: list<string>, env: array<string, string|false>}> */
            public array $calls = [];

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->calls[] = ['command' => $command, 'env' => $environment];
                if (isset($environment['APP_CONFIG_CACHE'])) {
                    file_put_contents($environment['APP_CONFIG_CACHE'], 'ok');
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                return '[]';
            }
        };
        $hadServer = array_key_exists('COMPOSER_BINARY', $_SERVER);
        $prevServer = $_SERVER['COMPOSER_BINARY'] ?? null;
        $prevEnv = getenv('COMPOSER_BINARY');
        $phar = $project->root.'/composer.phar';
        file_put_contents($phar, "<?php\n");
        try {
            unset($_SERVER['COMPOSER_BINARY']);
            putenv('COMPOSER_BINARY');
            expect(new Runner($project->root, $executor)->run(['ci']))->toBe(0)
                ->and($executor->calls[0]['command'])->toBe(['composer', 'test'])
                ->and($executor->calls[0]['env'])->toBe([
                    'COMPOSER' => $project->root.'/composer.json',
                    'COMPOSER_SKIP_SCRIPTS' => false,
                ]);
            $_SERVER['COMPOSER_BINARY'] = $phar;
            expect(new Runner($project->root, $executor)->run(['ci']))->toBe(0)
                ->and($executor->calls[2]['command'])->toBe([PHP_BINARY, $phar, 'test']);
        } finally {
            if ($hadServer) {
                $_SERVER['COMPOSER_BINARY'] = $prevServer;
            } else {
                unset($_SERVER['COMPOSER_BINARY']);
            }
            putenv($prevEnv === false ? 'COMPOSER_BINARY' : 'COMPOSER_BINARY='.$prevEnv);
        }
    });
});

it('enforces Laravel 13 store and database methods, raw Expressions, fail-closed cache clears and dynamic callables', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"store:billing":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"store:local":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]}}',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Query\Expression;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
final readonly class Issue {
    public function ok(FilesystemAdapter $adapter): void {
        Invoice::query()->fromQuery('SELECT * FROM invoices where id = ?', [1]);
        DB::select('select 1', [new Expression('1')]);
        $adapter->copyToDisk('billing', 'a', 'b');
    }
    public function badFailClosed(Store $store): void {
        Cache::store('billing')->clear();
        $store->flush();
        Cache::flushLocks();
    }
}
PHP,
        'app/Features/Billing/Queries/Bad.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use App\Features\Billing\Models\Invoice;
use Closure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
final readonly class Bad {
    /**
     * @param HasMany<Invoice, Invoice> $rel
     * @param BelongsToMany<Invoice, Invoice> $belongsToMany
     * @param Factory<Invoice> $factory
     * @param literal-string $dyn
     */
    public function run(
        Builder $query,
        HasMany $rel,
        BelongsToMany $belongsToMany,
        Factory $factory,
        FilesystemAdapter $adapter,
        string $dyn,
    ): void {
        $query->from('foreign_tbl')->updateFrom(['total' => 1]);
        $rel->rawUpdate(['total' => 1]);
        Invoice::query()->fillAndInsert([['id' => 1]]);
        $rel->createOrRestore(['id' => 1]);
        Invoice::query()->incrementOrCreate(['id' => 1], 'total');
        $factory->createOne(['id' => 1]);
        $rel->forceCreateMany([['id' => 1]]);
        Invoice::forceDestroy([1]);
        $belongsToMany->touchIfTouching();
        $query->from('foreign_tbl')->insertOrIgnoreReturning([['id' => 1]], ['id']);
        $adapter->copyToDisk('foreign_disk', 'a', 'b');
        $adapter->moveToDisk('foreign_disk', 'a', 'b');
        Cache::flexible('k', [1, 2], static fn (): int => 1);
        Invoice::query()->fromQuery('DELETE FROM invoices');
        $query->rawValue($dyn);
        $query->selectExpression($dyn, 'alias');
        new Expression($dyn);
        $callable = Closure::fromCallable([DB::class, 'statement']);
        unset($callable);
        call_user_func([DB::class, 'statement'], 'DELETE FROM invoices');
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress',
            'app/Features/Billing/Models',
            'app/Features/Billing/Actions/Issue.php',
            'app/Features/Billing/Queries/Bad.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $issueErrors = $report['files'][$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        $badErrors = $report['files'][$project->root.'/app/Features/Billing/Queries/Bad.php']['messages'] ?? [];
        $badIdentifiers = array_values(array_unique(array_column($badErrors, 'identifier')));
        sort($badIdentifiers);
        expect($process->isSuccessful())->toBeFalse()
            ->and($issueErrors)->toHaveCount(3)
            ->and(array_column($issueErrors, 'identifier'))->toBe(['architecture.writeOwner', 'architecture.writeOwner', 'architecture.writeOwner'])
            ->and($badErrors)->toHaveCount(19)
            ->and($badIdentifiers)->toBe(['architecture.rawSql', 'architecture.writeOwner'])
            ->and(implode("\n", array_column($badErrors, 'message')))->toContain('table:foreign_tbl', 'table:invoices', 'store:foreign_disk', 'SQL mutation', 'Raw SQL rawvalue()', 'Raw SQL selectexpression()', 'Raw SQL Expression', 'dynamic callables');
    });
});

it('rejects Eloquent retargeting, BelongsToMany pivot writes, non-final/touch/mutable models, unowned unions and unsafe conditional builders', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue","App\\\\Features\\\\Billing\\\\Actions\\\\BadWhen"],"table:tags":["App\\\\Features\\\\Billing\\\\Actions\\\\UnionOwner"]}}',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; /** @method static \Illuminate\Database\Eloquent\Builder<static> from(string $table) */ final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/Tag.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class Tag extends \Illuminate\Database\Eloquent\Model { protected $table = "tags"; }',
        'app/Features/Billing/Models/TouchInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class TouchInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; /** @var list<string> */ protected $touches = ["tags"]; }',
        'app/Features/Billing/Models/MutableInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class MutableInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function rename(): void { $this->table = "users"; } }',
        'app/Features/Billing/Models/OpenInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; class OpenInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
final readonly class Issue {
    public function safe(bool $flag): void {
        Invoice::query()->when($flag, fn ($q) => $q->where('id', 1))->update(['total' => 1]);
        Invoice::query()->when($flag, function ($q) use ($flag) {
            if ($flag) {
                $q->where('id', 1);
            }

            return $q;
        })->update(['total' => 2]);
    }
}
PHP,
        'app/Features/Billing/Actions/UnionOwner.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; use App\Features\Billing\Models\Tag; final readonly class UnionOwner { public function saveUnion(Invoice|Tag $model): void { $model->save(); } }',
        'app/Features/Billing/Actions/BadWhen.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
use Closure;
use Illuminate\Support\Facades\DB;
function do_something(mixed $v): void {}
final readonly class BadWhen {
    public function bad(bool $flag, Closure|bool $cond): void {
        Invoice::query()->getConnection()->delete('DELETE FROM invoices');
        Invoice::query()->when($flag, fn ($q) => $q->from('users'))->update(['total' => 1]);
        Invoice::query()->when($flag, fn ($q) => DB::table('users'))->update(['total' => 1]);
        Invoice::query()->when($flag, function ($q) {
            $alias = $q->where('a', 1);
            $alias->from('users');

            return $alias;
        })->update(['total' => 1]);
        Invoice::query()->when($flag, function ($q) {
            do_something($q->where('a', 1));

            return $q;
        })->update(['total' => 1]);
        Invoice::query()->when($flag, fn ($q) => $q->where('a', 1), fn ($q) => $q->from('users'))->update(['total' => 1]);
        Invoice::query()->when(fn ($q) => $q->from('users'), fn ($q) => $q->where('a', 1))->update(['total' => 1]);
        Invoice::query()->when($cond, fn ($q) => $q->where('a', 1))->update(['total' => 1]);
    }
}
PHP,
        'app/Features/Billing/Queries/Bad.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use App\Features\Billing\Models\Invoice;
use App\Features\Billing\Models\MutableInvoice;
use App\Features\Billing\Models\OpenInvoice;
use App\Features\Billing\Models\Tag;
use App\Features\Billing\Models\TouchInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
final readonly class Bad {
    /** @param Factory<Invoice> $factory */
    public function run(
        Builder $qb,
        BelongsToMany $pivot,
        Factory $factory,
        Invoice|Tag $union,
        TouchInvoice $touch,
        MutableInvoice $mutable,
        OpenInvoice $open,
    ): void {
        Invoice::query()->from('users')->delete();
        Invoice::from('users')->delete();
        Invoice::query()->setQuery($qb)->delete();
        Invoice::query()->setModel(new Tag)->delete();
        (new Invoice)->setTable('users')->save();
        $pivot->create(['tag_id' => 1]);
        $pivot->save(new Tag);
        $factory->create();
        $union->save();
        $touch->save();
        $mutable->save();
        $open->save();
    }
}
PHP,
    ]), function (Project $project): void {
        $manifest = $project->manifest('app/Features/Billing/feature.json');
        $manifest['owns']['table:invoices'][] = 'App\Features\Billing\Actions\UnionOwner';
        file_put_contents($project->root.'/app/Features/Billing/feature.json', json_encode($manifest, JSON_THROW_ON_ERROR));

        new Installer($project)->install();
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress',
            'app/Features/Billing/Models',
            'app/Features/Billing/Actions/Issue.php',
            'app/Features/Billing/Actions/UnionOwner.php',
            'app/Features/Billing/Actions/BadWhen.php',
            'app/Features/Billing/Queries/Bad.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        $badWhenErrors = $files[$project->root.'/app/Features/Billing/Actions/BadWhen.php']['messages'] ?? [];
        $badQueryErrors = $files[$project->root.'/app/Features/Billing/Queries/Bad.php']['messages'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and($files[$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [])->toBe([])
            ->and($files[$project->root.'/app/Features/Billing/Actions/UnionOwner.php']['messages'] ?? [])->toBe([])
            ->and($badWhenErrors)->toHaveCount(19)
            ->and(array_values(array_unique(array_column($badWhenErrors, 'identifier'))))->toBe(['architecture.writeOwner'])
            ->and($badQueryErrors)->toHaveCount(17)
            ->and(array_values(array_unique(array_column($badQueryErrors, 'identifier'))))->toBe(['architecture.writeOwner'])
            ->and($process->getOutput())->toContain('Retargeting an Eloquent model builder', 'Unregistered durable mutation');
    });
});

it('enforces focused-package SQL boundaries, non-Migration exclusions in migrations dir and conservative SQL read checks', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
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
        DB::select('SELECT * FROM invoices FOR UPDATE');
        DB::select('WITH x AS (SELECT 1) SELECT * FROM x');
        DB::select('SELECT replace(?, ?, ?)', ['sample', 's', 'S']);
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
            '--configuration=.dune/phpstan.neon',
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

it('matches Laravel router semantics for repeated, variadic, keyed, spread and parameterized route middleware', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/repeated.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("first")->middleware("second")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/a", fn () => "bad")->withoutMiddleware("second"); });',
        'app/Features/Billing/Routes/arrayfirst.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["first"], "second")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/b", fn () => "bad")->withoutMiddleware("first"); });',
        'app/Features/Billing/Routes/keyoverwrite.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "first", ...["k" => "second"]])->prefix("billing")->name("billing.")->group(function (): void { Route::get("/c", fn () => "bad")->withoutMiddleware("second"); });',
        'app/Features/Billing/Routes/spreadgroup.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::group(["middleware" => "first", "prefix" => "/", "as" => "billing.", ...["middleware" => []]], function (): void { Route::get("/d", fn () => "bad"); });',
        'app/Features/Billing/Routes/paramstrip.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("FixtureStamp:arg")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/e", fn () => "bad")->withoutMiddleware(FixtureStamp::class); });',
        'app/Features/Billing/Routes/emptyexclusion.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("first")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/f", fn () => "ok")->withoutMiddleware([]); });',
        'app/Features/Billing/Routes/paramkeep.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("Stamp:live")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/g", fn () => "ok")->withoutMiddleware("Stamp:other"); });',
        'app/Features/Billing/Routes/overwriteauth.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware([])->middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/h", fn () => "ok"); });',
        'app/Features/Billing/Routes/arraykeywin.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["gate" => "", "gate" => "auth"])->prefix("billing")->name("billing.")->group(function (): void { Route::get("/i", fn () => "ok"); });',
        'app/Features/Billing/Routes/arraykeyblank.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["gate" => "auth", "gate" => ""])->prefix("billing")->name("billing.")->group(function (): void { Route::get("/j", fn () => "bad"); });',
        'app/Features/Billing/Routes/paramexact.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("Stamp:live")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/k", fn () => "bad")->withoutMiddleware("Stamp:live"); });',
        'app/Features/Billing/Routes/zero.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("0")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/l", fn () => "bad"); });',
        'app/Features/Billing/Routes/registrarkeyoverwrite.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->withoutMiddleware(["k" => "auth"])->withoutMiddleware(["k" => "other"])->group(function (): void { Route::get("/m", fn () => "ok"); });',
        'app/Features/Billing/Routes/routekeyoverwrite.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/n", fn () => "ok")->withoutMiddleware(["k" => "auth"])->withoutMiddleware(["k" => "other"]); });',
        'app/Features/Billing/Routes/nestedgrouprecursive.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->withoutMiddleware(["k" => "auth"])->group(function (): void { Route::withoutMiddleware(["k" => "other"])->group(function (): void { Route::get("/o", fn () => "bad"); }); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'repeated.php:1 [route-group]',
            'arrayfirst.php:1 [route-group]',
            'keyoverwrite.php:1 [route-group]',
            'spreadgroup.php:1 [route-group]',
            'paramstrip.php:1 [route-group]',
            'arraykeyblank.php:1 [route-group]',
            'paramexact.php:1 [route-group]',
            'zero.php:1 [route-group]',
            'nestedgrouprecursive.php:1 [route-group]',
        )->not->toContain('emptyexclusion.php', 'paramkeep.php', 'overwriteauth.php', 'arraykeywin.php', 'registrarkeyoverwrite.php', 'routekeyoverwrite.php');
    });
});

it('rejects instance-forwarded retargeting, standalone unsafe callbacks, touch-relation methods/appends and validates cross-disk moveToDisk sources', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"],"store:billing":["App\\\\Features\\\\Billing\\\\Actions\\\\MoveOk","App\\\\Features\\\\Billing\\\\Actions\\\\MovePartialOwner"],"store:local":["App\\\\Features\\\\Billing\\\\Actions\\\\MoveOk"]}}',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; /** @method \Illuminate\Database\Eloquent\Builder<static> from(string $table) */ final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/TouchRelationsModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class TouchRelationsModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function getTouchedRelations(): array { return ["tags"]; } }',
        'app/Features/Billing/Models/TouchesAppendModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class TouchesAppendModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function addTouch(): void { $this->touches[] = "tags"; } }',
        'app/Features/Billing/Models/TouchOwnersMethodModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class TouchOwnersMethodModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function touchOwners(): void {} }',
        'app/Features/Billing/Host/Disks.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Host; use Illuminate\Contracts\Foundation\Application; use Illuminate\Filesystem\FilesystemAdapter; use Illuminate\Filesystem\FilesystemManager; /** @method FilesystemAdapter disk(?string $name = null) */ final class Disks extends FilesystemManager { public function __construct(Application $app) { parent::__construct($app); } }',
        'app/Features/Billing/Actions/MoveOk.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Host\Disks;
final readonly class MoveOk {
    public function run(Disks $disks): void {
        $disks->disk('local')->moveToDisk('billing', 'a', 'b');
    }
}
PHP,
        'app/Features/Billing/Actions/MovePartialOwner.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Host\Disks;
final readonly class MovePartialOwner {
    public function run(Disks $disks): void {
        $disks->disk('local')->moveToDisk('billing', 'a', 'b');
    }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Host\Disks;
use App\Features\Billing\Models\Invoice;
use App\Features\Billing\Models\TouchOwnersMethodModel;
use App\Features\Billing\Models\TouchRelationsModel;
use App\Features\Billing\Models\TouchesAppendModel;
final readonly class Issue {
    public function bad(
        bool $flag,
        Invoice $invoice,
        TouchRelationsModel $tr,
        TouchesAppendModel $ta,
        TouchOwnersMethodModel $to,
        Disks $disks,
    ): void {
        $invoice->from('other')->update(['total' => 1]);
        $invoice->setTouchedRelations(['tags']);
        $b1 = Invoice::query();
        $b1->when($flag, fn ($q) => $q->getQuery()->from('other'));
        $b1->update(['total' => 1]);
        $b2 = Invoice::query();
        $b2->when($flag, fn ($q) => $q->withGlobalScope('s', static fn () => null));
        $b3 = Invoice::query();
        $b3->tap(fn ($q) => $q->getQuery()->from('other'));
        Invoice::query()->getQuery()->from('other');
        $tr->save();
        $ta->save();
        $to->save();
        $disks->disk('local')->moveToDisk('billing', 'a', 'b');
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress',
            'app/Features/Billing/Host/Disks.php',
            'app/Features/Billing/Models',
            'app/Features/Billing/Actions/MoveOk.php',
            'app/Features/Billing/Actions/MovePartialOwner.php',
            'app/Features/Billing/Actions/Issue.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        $partialErrors = $files[$project->root.'/app/Features/Billing/Actions/MovePartialOwner.php']['messages'] ?? [];
        $issueErrors = $files[$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and($files[$project->root.'/app/Features/Billing/Actions/MoveOk.php']['messages'] ?? [])->toBe([])
            ->and($partialErrors)->toHaveCount(1)
            ->and($partialErrors[0]['message'] ?? '')->toContain('store:local')
            ->and($issueErrors)->toHaveCount(14)
            ->and(implode("\n", array_column($issueErrors, 'message')))->toContain('Unregistered durable mutation of store:billing, store:local.')
            ->and(array_values(array_unique(array_column($issueErrors, 'identifier'))))->toBe(['architecture.writeOwner']);
    });
});

it('exempts same-namespace local helper functions while tightening Drivers imports to canonical service providers', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Names.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; function resolve(): void {} final readonly class Names { public function ok(): void { resolve(); } public function bad(): void { \\resolve(\\stdClass::class); } }',
        'packages/alpha/composer.json' => '{"name":"example/alpha","autoload":{"psr-4":{"Example\\\\Alpha\\\\":"src/"}}}',
        'packages/alpha/src/Contracts/One.php' => '<?php declare(strict_types=1); namespace Example\\Alpha\\Contracts; interface One {}',
        'packages/alpha/src/Drivers/One.php' => '<?php declare(strict_types=1); namespace Example\\Alpha\\Drivers; final class One implements \\Example\\Alpha\\Contracts\\One {}',
        'packages/alpha/src/AlphaServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Alpha; final class AlphaServiceProvider { public function bind(): string { return \\Example\\Alpha\\Drivers\\One::class; } }',
        'packages/alpha/src/Services/ServiceProvider.php' => '<?php declare(strict_types=1); namespace Example\\Alpha\\Services; final class ServiceProvider { public function own(): string { return \\Example\\Alpha\\Drivers\\One::class; } public function cross(): string { return \\Example\\Beta\\Drivers\\Two::class; } }',
        'packages/beta/composer.json' => '{"name":"example/beta","autoload":{"psr-4":{"Example\\\\Beta\\\\":"src/"}}}',
        'packages/beta/src/Drivers/Two.php' => '<?php declare(strict_types=1); namespace Example\\Beta\\Drivers; final class Two { public function bad(): string { return \\Example\\Alpha\\Drivers\\One::class; } }',
    ]), function (Project $project): void {
        $errors = new Architecture($project)->check();
        $joined = implode("\n", $errors);
        $namesErrors = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/Names.php')));
        expect($namesErrors)->toHaveCount(1)
            ->and($namesErrors[0])->toContain('[banned-footgun] Replace resolve()')
            ->and($joined)->toContain('packages/alpha/src/Services/ServiceProvider.php:1 [layer-direction]', 'packages/beta/src/Drivers/Two.php:1 [layer-direction]')
            ->not->toContain('AlphaServiceProvider.php');
    });
});

it('allows safe chained tap and pipe mutations while rejecting multi-hop getQuery retargeting, QueryBuilder::$from writes and destructured/named-arg model mutations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue","App\\\\Features\\\\Billing\\\\Actions\\\\SafeChains"]}}',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/SpliceTouchesModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class SpliceTouchesModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function mutate(): void { array_splice(replacement: ["tags"], array: $this->touches, offset: 0, length: 0); } }',
        'app/Features/Billing/Models/DestructTableModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class DestructTableModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function mutate(): void { [$this->table] = ["archive_invoices"]; } }',
        'app/Features/Billing/Models/QuotedTableModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class QuotedTableModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function mutate(): void { $this->{"table"} = "archive_invoices"; } }',
        'app/Features/Billing/Models/ForeachTableModel.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class ForeachTableModel extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function mutate(): void { foreach (["archive_invoices"] as $this->table) {} } }',
        'app/Features/Billing/Actions/SafeChains.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\DB;
final readonly class SafeChains {
    public function ok(): void {
        Invoice::query()->tap(fn ($q) => $q->where('id', 1))->update(['total' => 1]);
        Invoice::query()->pipe(fn ($q) => $q->where('id', 1))->update(['total' => 1]);
        DB::table('invoices')->tap(fn ($q) => $q->where('id', 1))->update(['total' => 1]);
        DB::table('invoices')->pipe(fn ($q) => $q->where('id', 1))->update(['total' => 1]);
    }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\DestructTableModel;
use App\Features\Billing\Models\ForeachTableModel;
use App\Features\Billing\Models\Invoice;
use App\Features\Billing\Models\QuotedTableModel;
use App\Features\Billing\Models\SpliceTouchesModel;
use Illuminate\Database\Query\Builder;
final readonly class Issue {
    public function bad(
        Builder $qb,
        SpliceTouchesModel $splice,
        DestructTableModel $destruct,
        QuotedTableModel $quoted,
        ForeachTableModel $loop,
    ): void {
        Invoice::query()->getQuery()->where('id', 1)->from('other_orders');
        $orders = Invoice::query();
        $orders->getQuery()->where('id', 1)->from('other_orders');
        $orders->update(['total' => 1]);
        Invoice::query()->toBase()->where('id', 1)->from('other_orders');
        $qb->from = 'other_orders';
        $qb->{'from'} = 'other_orders';
        [$qb->from] = ['other_orders'];
        $target =& $qb->from;
        $target = 'other_orders';
        $refs = [&$qb->from];
        unset($target, $refs);
        $splice->save();
        $destruct->save();
        $quoted->save();
        $loop->save();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress',
            'app/Features/Billing/Models',
            'app/Features/Billing/Actions/SafeChains.php',
            'app/Features/Billing/Actions/Issue.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        $issueErrors = $files[$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        expect($process->isSuccessful())->toBeFalse()
            ->and($files[$project->root.'/app/Features/Billing/Actions/SafeChains.php']['messages'] ?? [])->toBe([])
            ->and($issueErrors)->toHaveCount(12)
            ->and(array_values(array_unique(array_column($issueErrors, 'identifier'))))->toBe(['architecture.writeOwner']);
    });
});

it('requires guaranteed loading before exempting local namespace helper functions and scopes autoload.files by manifest', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"},"files":["app/Features/Billing/Actions/LoadedHelpers.php"]},"scripts":{"test":["pest --parallel"]}}',
        'app/Features/Billing/Actions/SeparateHelper.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; function resolve(): void {}',
        'app/Features/Billing/Actions/LoadedHelpers.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; function app(): void {}',
        'app/Features/Billing/Actions/ConditionalFunc.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; if (false) { function resolve(): void {} } final readonly class ConditionalFunc { public function run(): void { resolve(); } }',
        'app/Features/Billing/Actions/Caller.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Caller { public function unloaded(): void { resolve(); } public function loaded(): void { app(); } }',
    ]), function (Project $project): void {
        $errors = new Architecture($project)->check();
        $callerErrors = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/Caller.php')));
        $conditionalErrors = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/ConditionalFunc.php')));
        expect($callerErrors)->toHaveCount(1)
            ->and($callerErrors[0])->toContain('[banned-footgun] Replace resolve()')
            ->and($conditionalErrors)->toHaveCount(1)
            ->and($conditionalErrors[0])->toContain('[banned-footgun] Replace resolve()');
    });

    duneFixture([
        'composer.json' => '{"name":"example/mono","autoload":{"psr-4":{"Example\\\\Core\\\\":"src/"},"files":["src/Helpers.php"]},"extra":{"dune":{"application":"demo"}}}',
        'src/Helpers.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; function resolve(): void {}',
        'demo/composer.json' => '{"name":"example/demo","autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'demo/artisan' => '#!/usr/bin/env php',
        'demo/app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{}}',
        'demo/app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
        'demo/app/Features/Billing/Actions/DemoCaller.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class DemoCaller { public function run(): void { resolve(); } }',
    ], function (Project $project): void {
        $errors = new Architecture($project)->check();
        $demoErrors = array_values(array_filter($errors, static fn (string $line): bool => str_contains($line, 'Actions/DemoCaller.php')));
        expect($demoErrors)->toHaveCount(1)
            ->and($demoErrors[0])->toContain('[banned-footgun] Replace resolve()');
    });

    duneFixture([
        'composer.json' => '{"name":"example/core","autoload":{"psr-4":{"Example\\\\Core\\\\":"packages/core/src/"},"files":["packages/core/src/helpers.php"]}}',
        'packages/core/src/helpers.php' => '<?php declare(strict_types=1); namespace Example\\Core\\Actions; function resolve(): void {}',
        'packages/core/src/Actions/Run.php' => '<?php declare(strict_types=1); namespace Example\\Core\\Actions; final readonly class Run { public function handle(): void { resolve(); } }',
    ], function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('allows read-only table and from accesses while rejecting by-ref escapes, public/hook properties and foreach/unset QueryBuilder::$from mutations', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue","App\\\\Features\\\\Billing\\\\Actions\\\\SafeReads"]}}',
        'app/Features/Billing/Models/SafeTableModel.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Models;
final class SafeTableModel extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'invoices';

    public function readKeyAndLength(): int
    {
        $map = [];
        $key = $this->table;
        $map[$this->table] = 1;
        unset($map[$this->table]);

        return is_string($this->table) ? strlen($this->table) + strlen((string) $key) + count($map) : 0;
    }
}
PHP,
        'app/Features/Billing/Models/ByRefReturnTableModel.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class ByRefReturnTableModel extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function &leak(): mixed { return $this->table; } }',
        'app/Features/Billing/Models/ByRefArgTableModel.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class ByRefArgTableModel extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function run(): void { $this->mutate($this->table); } private function mutate(mixed &$target): void { $target = "other_invoices"; } }',
        'app/Features/Billing/Models/GlobalByRefArgTableModel.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; function mutate_model_table(mixed &$target): void { $target = "other_invoices"; } final class GlobalByRefArgTableModel extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function run(): void { mutate_model_table($this->table); } }',
        'app/Features/Billing/Models/PublicTableModel.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class PublicTableModel extends \\Illuminate\\Database\\Eloquent\\Model { public $table = "invoices"; }',
        'app/Features/Billing/Actions/SafeReads.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\SafeTableModel;
use Illuminate\Database\Query\Builder;
final readonly class SafeReads
{
    public function ok(SafeTableModel $safe, Builder $qb): int
    {
        $safe->save();
        $map = [];
        if (is_string($qb->from)) {
            $map[$qb->from] = 1;

            return strlen($qb->from) + count($map);
        }

        return 0;
    }
}
PHP,
        'app/Features/Billing/Actions/Issue.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\ByRefArgTableModel;
use App\Features\Billing\Models\ByRefReturnTableModel;
use App\Features\Billing\Models\GlobalByRefArgTableModel;
use App\Features\Billing\Models\PublicTableModel;
use Illuminate\Database\Query\Builder;
function mutate_qb_from(mixed &$target): void
{
    $target = 'other_invoices';
}
final readonly class Issue
{
    public function &leakFrom(Builder $qb): mixed
    {
        return $qb->from;
    }

    public function bad(
        Builder $qb,
        ByRefReturnTableModel $byRefReturn,
        ByRefArgTableModel $byRefArg,
        GlobalByRefArgTableModel $globalByRefArg,
        PublicTableModel $publicTable,
    ): void {
        foreach (['other_invoices'] as $qb->from) {
        }
        unset($qb->from);
        $arrow = static fn &(Builder $inner): mixed => $inner->from;
        mutate_qb_from($qb->from);
        $byRefReturn->save();
        $byRefArg->save();
        $globalByRefArg->save();
        $publicTable->save();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress',
            'app/Features/Billing/Models',
            'app/Features/Billing/Actions/SafeReads.php',
            'app/Features/Billing/Actions/Issue.php',
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        $issueErrors = $files[$project->root.'/app/Features/Billing/Actions/Issue.php']['messages'] ?? [];
        $writeOwnerErrors = array_values(array_filter($issueErrors, static fn (array $error): bool => ($error['identifier'] ?? null) === 'architecture.writeOwner'));
        expect($process->isSuccessful())->toBeFalse()
            ->and($files[$project->root.'/app/Features/Billing/Actions/SafeReads.php']['messages'] ?? [])->toBe([])
            ->and($writeOwnerErrors)->toHaveCount(9);
    });
});

it('rejects nested colliding route middleware keys and pre-route, action-array, and resource exclusions', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/nestedremovedcollision.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->withoutMiddleware(["k" => "other1"])->group(function (): void { Route::withoutMiddleware(["k" => "other2"])->group(function (): void { Route::get("/a", fn () => "bad"); }); });',
        'app/Features/Billing/Routes/nestedaddedcollision.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "auth"])->prefix("billing")->name("billing.")->group(function (): void { Route::middleware(["k" => "web"])->group(function (): void { Route::get("/b", fn () => "bad"); }); });',
        'app/Features/Billing/Routes/preroutestrip.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::withoutMiddleware("auth")->get("/c", fn () => "bad"); });',
        'app/Features/Billing/Routes/actionarraystrip.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/d", ["uses" => fn () => "bad", "excluded_middleware" => ["auth"]]); });',
        'app/Features/Billing/Routes/resourcestrip.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::resource("items", "BillingController", ["excluded_middleware" => ["auth"]]); });',
        'app/Features/Billing/Routes/withoutmiddlewarefor.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::resource("items", "BillingController")->withoutMiddlewareFor(["index"], "auth"); });',
        'app/Features/Billing/Routes/attributemiddlewareinvalid.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::attribute("middleware", "")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/e", fn () => "bad"); });',
        'app/Features/Billing/Routes/registrarmiddlewarecollision.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "auth"])->prefix("billing")->name("billing.")->group(function (): void { Route::middleware(["k" => "web"])->get("/f", fn () => "bad"); });',
        'app/Features/Billing/Routes/controllertuple.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::get("/g", ["BillingController", "show"]); });',
        'app/Features/Billing/Routes/collisionresolved.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->withoutMiddleware(["k" => "other1"])->group(function (): void { Route::withoutMiddleware(["k" => "other2"])->group(function (): void { Route::get("/h", fn () => "ok")->withoutMiddleware(["k" => "other3"]); }); });',
        'app/Features/Billing/Routes/preroutekeep.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("billing")->name("billing.")->group(function (): void { Route::withoutMiddleware("other")->get("/i", fn () => "ok"); });',
        'app/Features/Billing/Routes/peractionkeep.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["auth", "throttle"])->prefix("billing")->name("billing.")->group(function (): void { Route::resource("items", "BillingController", ["excluded_middleware_for" => ["index" => ["auth"], "show" => ["throttle"]]]); });',
        'app/Features/Billing/Routes/resourcewithoutforok.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["auth", "throttle"])->prefix("billing")->name("billing.")->group(function (): void { Route::resource("items", "BillingController")->withoutMiddlewareFor(["index"], "auth")->withoutMiddlewareFor(["show"], "throttle"); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'nestedremovedcollision.php:1 [route-group]',
            'nestedaddedcollision.php:1 [route-group]',
            'preroutestrip.php:1 [route-group]',
            'actionarraystrip.php:1 [route-group]',
            'resourcestrip.php:1 [route-group]',
            'withoutmiddlewarefor.php:1 [route-group]',
            'attributemiddlewareinvalid.php:1 [route-group]',
            'registrarmiddlewarecollision.php:1 [route-group]',
        )->not->toContain(
            'controllertuple.php',
            'collisionresolved.php',
            'preroutekeep.php',
            'peractionkeep.php',
            'resourcewithoutforok.php',
        );
    });
});

it('discovers regular features under POSIX source paths containing literal backslashes', function (): void {
    if (DIRECTORY_SEPARATOR !== '/') {
        return;
    }

    duneFixture(duneApp(), function (Project $project): void {
        new Installer($project)->install();
        $scaffolder = new Scaffolder($project);
        $scaffolder->plan($scaffolder->platform('app/', true), true);
        $slashBase = sys_get_temp_dir().'/dune-scanner-'.bin2hex(random_bytes(8));
        $source = $slashBase.'/foo\\bar/app';
        mkdir($source.'/Features/Orders', 0775, true);
        file_put_contents($source.'/Features/Orders/feature.json', '{"schema":1,"name":"Orders","owns":{}}');
        file_put_contents(
            $source.'/Features/Orders/FeatureServiceProvider.php',
            '<?php declare(strict_types=1); namespace App\\Features\\Orders; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
        );

        try {
            $probe = <<<'PHP'
namespace Illuminate\Support {
    abstract class ServiceProvider {}
}
namespace Illuminate\Contracts\Foundation {
    interface Application {}
}
namespace {
    function base_path(): string
    {
        global $argv;

        return $argv[1];
    }
    require_once $argv[1].'/app/Platform/FeatureModule.php';
    require_once $argv[1].'/app/Platform/CatalogScanner.php';
    require_once $argv[2].'/Features/Orders/FeatureServiceProvider.php';
    $catalog = \App\Platform\CatalogScanner::scan($argv[2], 'App', 'FeatureServiceProvider');
    if (($catalog['features'] ?? null) !== ['Orders' => 'Features/Orders']) {
        exit(1);
    }
}
PHP;
            new Process([PHP_BINARY, '-r', $probe, $project->root, $source], $project->root)->mustRun();
        } finally {
            @unlink($source.'/Features/Orders/FeatureServiceProvider.php');
            @unlink($source.'/Features/Orders/feature.json');
            @rmdir($source.'/Features/Orders');
            @rmdir($source.'/Features');
            @rmdir($source);
            @rmdir($slashBase.'/foo\\bar');
            @rmdir($slashBase);
        }
        expect(true)->toBeTrue();
    });
});

it('matches Laravel 13 resource-route middleware precedence and option validation', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/r1.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->withoutMiddleware(["k" => "o1"])->group(function (): void { Route::resource("items", "C")->only(["index"])->withoutMiddleware(["k" => "o2"]); });',
        'app/Features/Billing/Routes/r4.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["auth", "throttle"])->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware_for" => ["index" => "auth"]])->only(["index"]); });',
        'app/Features/Billing/Routes/r8.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "auth"])->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only(["index"])->middleware(["k" => "web"]); });',
        'app/Features/Billing/Routes/r10.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::withoutMiddleware("auth")->resource("items", "C", ["excluded_middleware" => ["other"]])->only(["index"]); });',
        'app/Features/Billing/Routes/r13.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->withoutMiddleware(["k" => "o1"])->group(function (): void { Route::withoutMiddleware(["k" => "o2"])->group(function (): void { Route::resource("items", "C")->only(["index"])->withoutMiddleware(["k" => "o3"]); }); });',
        'app/Features/Billing/Routes/r15.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "auth"])->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only(["index"])->middlewareFor(["index"], ["k" => "web"]); });',
        'app/Features/Billing/Routes/r16.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware" => "auth"])->only(["index"]); });',
        'app/Features/Billing/Routes/r17.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware" => "other"])->only(["index"])->withoutMiddlewareFor(["index"], "other2"); });',
        'app/Features/Billing/Routes/r2.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::withoutMiddleware(["k" => "auth"])->resource("items", "C")->only(["index"])->withoutMiddleware(["k" => "o2"]); });',
        'app/Features/Billing/Routes/r3.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware" => ["k" => "auth"]])->only(["index"])->withoutMiddleware(["k" => "o2"]); });',
        'app/Features/Billing/Routes/r6.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->withoutMiddleware(["k" => "o1"])->group(function (): void { Route::resource("items", "C")->only(["index"])->withoutMiddlewareFor(["index"], ["k" => "o2"]); });',
        'app/Features/Billing/Routes/r7.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only(["index"])->withoutMiddlewareFor(["index"], "auth")->withoutMiddlewareFor(["index"], "other"); });',
        'app/Features/Billing/Routes/r9.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "auth"])->prefix("b")->name("b.")->group(function (): void { Route::get("/x", fn () => "ok")->middleware(["k" => "web"]); });',
        'app/Features/Billing/Routes/r11.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware" => ["k" => "auth"]])->only(["index"])->withoutMiddlewareFor(["index"], ["k" => "other"]); });',
        'app/Features/Billing/Routes/r14.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["k" => "auth"])->prefix("b")->name("b.")->group(function (): void { Route::middleware(["k" => "web"])->resource("items", "C", ["middleware" => ["k" => "api"]])->only(["index"])->middleware(["ok"]); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'r1.php:1 [route-group]',
            'r4.php:1 [route-group]',
            'r8.php:1 [route-group]',
            'r10.php:1 [route-group]',
            'r13.php:1 [route-group]',
            'r15.php:1 [route-group]',
            'r16.php:1 [route-group]',
            'r17.php:1 [route-group]',
        )->not->toContain(
            'r2.php',
            'r3.php',
            'r6.php',
            'r7.php',
            'r9.php',
            'r11.php',
            'r14.php',
        );
    });
});

it('matches Laravel 13 apiResource and apiSingleton action filters including creatable and dynamic only', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Routes/a1.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiResource("items", "C")->only(["create"])->withoutMiddlewareFor(["create"], "auth"); });',
        'app/Features/Billing/Routes/a2.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiSingleton("profile", "C")->only(["edit"])->withoutMiddlewareFor(["edit"], "auth"); });',
        'app/Features/Billing/Routes/a3.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiSingleton("profile", "C")->creatable()->withoutMiddlewareFor(["store"], "auth"); });',
        'app/Features/Billing/Routes/a8.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiResource("items", "C", ["only" => "create"])->withoutMiddlewareFor(["create"], "auth"); });',
        'app/Features/Billing/Routes/adyn.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiResource("items", "C")->only(config("billing.only"))->withoutMiddlewareFor(["create"], "auth"); });',
        'app/Features/Billing/Routes/a4.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiSingleton("profile", "C")->withoutMiddlewareFor(["store"], "auth"); });',
        'app/Features/Billing/Routes/a5.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiResource("items", "C")->only(["index"])->withoutMiddlewareFor(["create"], "auth"); });',
        'app/Features/Billing/Routes/a6.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::apiSingleton("profile", "C", ["except" => "destroy"])->creatable()->withoutMiddlewareFor(["destroy"], "auth"); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'a1.php:1 [route-group]',
            'a2.php:1 [route-group]',
            'a3.php:1 [route-group]',
            'a8.php:1 [route-group]',
            'adyn.php:1 [route-group]',
        )->not->toContain(
            'a4.php',
            'a5.php',
            'a6.php',
        );
    });
});

it('handles post-override route middleware, constructor resource except filters, null exclusions, dynamic options and trait unguard calls', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Concern.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; trait Concern { public static function reset(): void { self::unguard(); static::unguarded(static fn (): bool => true); } }',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { use Concern; protected $table = "invoices"; }',
        'app/Features/Billing/Routes/bad_override_slot.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["slot" => "first"])->prefix("b")->name("b.")->group(function (): void { Route::get("/x", fn () => "bad")->middleware(["slot" => "second"])->withoutMiddleware("second"); });',
        'app/Features/Billing/Routes/ok_override_slot.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["slot" => "first"])->prefix("b")->name("b.")->group(function (): void { Route::get("/x", fn () => "ok")->middleware(["slot" => "second"])->withoutMiddleware("first"); });',
        'app/Features/Billing/Routes/ok_constructor_except.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("first")->prefix("b")->name("b.")->group(function (): void { Route::apiResource("items", "C", ["except" => ["show"]])->except(["index"])->withoutMiddlewareFor("show", "first"); Route::apiSingleton("profile", "C", ["except" => ["destroy"]])->destroyable()->withoutMiddlewareFor("destroy", "first"); });',
        'app/Features/Billing/Routes/bad_dynamic_options.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; $options = ["excluded_middleware" => ["first"]]; Route::middleware("first")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", $options)->only("index"); });',
        'app/Features/Billing/Routes/ok_spread_for.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("first")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", [...["excluded_middleware_for" => ["index" => ["first"]]], "excluded_middleware_for" => ["show" => ["first"]]])->only(["index"]); Route::resource("other", "C", [...["middleware_for" => ["index" => ["a" => "x"]]], "middleware_for" => ["index" => ["a" => "y"]]])->only(["index"]); });',
        'app/Features/Billing/Routes/bad_spread_for.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("first")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", [...["excluded_middleware_for" => ["index" => ["first"]]], "excluded_middleware_for" => ["show" => ["first"]]])->only(["show"]); });',
        'app/Features/Billing/Routes/ok_null_exclusion.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("first")->prefix("b")->name("b.")->group(function (): void { Route::get("/n", fn () => "ok")->withoutMiddleware(null); Route::resource("nitems", "C", ["excluded_middleware" => null])->withoutMiddlewareFor("index", null); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'Concern.php:1 [banned-footgun]',
            'bad_override_slot.php:1 [route-group]',
            'bad_dynamic_options.php:1 [route-group]',
            'bad_spread_for.php:1 [route-group]',
        )->not->toContain(
            'ok_override_slot.php',
            'ok_constructor_except.php',
            'ok_spread_for.php',
            'ok_null_exclusion.php',
        );
    });
});

it('enforces single-arg middleware semantics, null option fallbacks, duplicate list keys, and non-model traits cleanly', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Support/HasLock.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Support; trait HasLock { private static function unguard(): string { return "ok"; } public function cleanup(): string { return self::unguard(); } }',
        'packages/ledger/src/Services/Locker.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Services; use Example\\Ledger\\Support\\HasLock; final class Locker { use HasLock; }',
        'packages/ledger/src/Support/OrphanModelHelper.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Support; trait OrphanModelHelper { public static function reset(): void { self::unguard(); } }',
        'app/Features/Billing/Routes/bad_res_extra_mw.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only("show")->middleware("guard", "extra")->withoutMiddleware(["auth", "guard"]); });',
        'app/Features/Billing/Routes/bad_res_empty_elem.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only("show")->middleware(["guard", ""]); });',
        'app/Features/Billing/Routes/bad_mw_null_keyed_for.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware(["policy" => "auth"])->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["only" => "show", "middleware" => null])->middlewareFor("show", ["policy" => "guard"]); });',
        'app/Features/Billing/Routes/ok_reg_extra_without.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::get("/x", fn () => "ok")->withoutMiddleware("other", "auth"); });',
        'app/Features/Billing/Routes/ok_without_for_null.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only("show")->withoutMiddlewareFor(null, "auth"); });',
        'app/Features/Billing/Routes/ok_star_key.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware_for" => ["*" => ["auth"]]])->only("show"); });',
        'app/Features/Billing/Routes/ok_mw_for_null_fallback.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["middleware" => "guard", "middleware_for" => ["show" => null], "excluded_middleware" => ["auth"]])->only("show"); });',
        'app/Features/Billing/Routes/ok_spread_for_null.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", [...["excluded_middleware_for" => ["show" => ["auth"]]], ...["excluded_middleware_for" => null]])->only("show"); });',
        'app/Features/Billing/Routes/ok_dup_key_only.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("auth")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["only" => [0 => "show", 0 => "update"], "excluded_middleware_for" => ["show" => ["auth"]]]); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'OrphanModelHelper.php:1 [banned-footgun]',
            'OrphanModelHelper.php:1 [package-host]',
            'bad_res_extra_mw.php:1 [route-group]',
            'bad_res_empty_elem.php:1 [route-group]',
            'bad_mw_null_keyed_for.php:1 [route-group]',
        )->not->toContain(
            'HasLock.php',
            'ok_reg_extra_without.php',
            'ok_without_for_null.php',
            'ok_star_key.php',
            'ok_mw_for_null_fallback.php',
            'ok_spread_for_null.php',
            'ok_dup_key_only.php',
        );
    });
});

it('allows read-only touches checks in owned models and passes standalone package PHPStan on generated ExtensionRegistry', function (): void {
    duneFixture([
        'composer.json' => json_encode([
            'name' => 'example/pkg',
            'autoload' => ['psr-4' => ['Example\\Pkg\\' => 'src/']],
        ], JSON_THROW_ON_ERROR),
        'src/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["Example\\\\Pkg\\\\Features\\\\Billing\\\\Actions\\\\SaveInvoice"]}}',
        'src/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace Example\\Pkg\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function hasTouchTargets(): bool { return $this->touches !== []; } }',
        'src/Features/Billing/Actions/SaveInvoice.php' => '<?php declare(strict_types=1); namespace Example\\Pkg\\Features\\Billing\\Actions; use Example\\Pkg\\Features\\Billing\\Models\\Invoice; final readonly class SaveInvoice { public function handle(Invoice $invoice): bool { return $invoice->save(); } }',
    ], function (Project $project): void {
        $scaffolder = new Scaffolder($project);
        $scaffolder->plan($scaffolder->platform('src', false), true);
        file_put_contents(
            $project->root.'/src/Features/Billing/FeatureModule.php',
            '<?php declare(strict_types=1); namespace Example\\Pkg\\Features\\Billing; final class FeatureModule implements \\Example\\Pkg\\Platform\\FeatureModule { public function register(\\Illuminate\\Contracts\\Foundation\\Application $app): void {} public function boot(\\Illuminate\\Contracts\\Foundation\\Application $app): void {} }',
        );
        new Installer($project)->install();
        $stan = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--no-progress', 'src'], $project->root);
        $stan->mustRun();
        expect($stan->getExitCode())->toBe(0);

        $standaloneStan = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--no-progress', 'src/Platform/ExtensionRegistry.php'], $project->root);
        $standaloneStan->mustRun();
        expect($standaloneStan->getExitCode())->toBe(0);

        file_put_contents(
            $project->root.'/src/Features/Billing/Models/Invoice.php',
            '<?php declare(strict_types=1); namespace Example\\Pkg\\Features\\Billing\\Models; final class Invoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function mutate(): void { $this->touches[] = "customer"; } }',
        );
        $badStan = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--no-progress', 'src'], $project->root);
        $badStan->run();
        expect($badStan->getExitCode())->not->toBe(0)
            ->and($badStan->getOutput().$badStan->getErrorOutput())->toContain('architecture.writeOwner');
    });
});

it('invalidates warm PHPStan ownership cache on model body or helper by-ref changes and catches by-ref destructuring', function (): void {
    $modelBase = '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; use Illuminate\\Database\\Eloquent\\Model; final class Invoice extends Model { protected $table = "invoices"; public function prepare(): void {} }';
    $modelMutate = '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; use Illuminate\\Database\\Eloquent\\Model; final class Invoice extends Model { protected $table = "invoices"; public function prepare(): void { $this->touches[] = "account"; } }';
    $modelHelperCall = '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; use App\\Features\\Billing\\Support\\TouchHelper; use Illuminate\\Database\\Eloquent\\Model; final class Invoice extends Model { protected $table = "invoices"; public function prepare(): void { TouchHelper::inspect($this->touches); } }';
    $helperVal = '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Support; final class TouchHelper { /** @param array<mixed> $items */ public static function inspect(array $items): void {} }';
    $helperRef = '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Support; final class TouchHelper { /** @param array<mixed> $items */ public static function inspect(array &$items): void {} }';

    duneFixture([
        'composer.json' => json_encode(['name' => 'example/app', 'autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR),
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\SaveInvoice"]}}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider {}',
        'app/Features/Billing/Models/Invoice.php' => $modelBase,
        'app/Features/Billing/Support/TouchHelper.php' => $helperVal,
        'app/Features/Billing/Actions/SaveInvoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\Invoice; final readonly class SaveInvoice { public function handle(Invoice $invoice): bool { return $invoice->save(); } }',
    ], function (Project $project) use ($modelBase, $modelMutate, $modelHelperCall, $helperVal, $helperRef): void {
        new Installer($project)->install();
        $cacheDir = $project->root.'/.phpstan-cache';
        mkdir($cacheDir, 0775, true);
        $baseNeon = (string) file_get_contents($project->root.'/.dune/phpstan.neon');
        $patchedNeon = preg_replace('/^parameters:\s*\n/m', "parameters:\n    tmpDir: ".$cacheDir."\n", $baseNeon);
        file_put_contents($project->root.'/.dune/test-phpstan.neon', $patchedNeon);

        $runStan = static function () use ($project): Process {
            $process = new Process([
                PHP_BINARY,
                dirname(__DIR__).'/vendor/bin/phpstan',
                'analyse',
                '--configuration=.dune/test-phpstan.neon',
                '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
                '--error-format=json',
                '--no-progress',
                'app',
            ], $project->root);
            $process->run();

            return $process;
        };

        $firstRun = $runStan();
        expect($firstRun->getExitCode())->toBe(0, $firstRun->getOutput().$firstRun->getErrorOutput());
        $beforeHash = new OwnershipCacheMeta($project->root)->getHash();
        file_put_contents($project->root.'/app/Features/Billing/Actions/SaveInvoice.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\Invoice; final readonly class SaveInvoice { public function handle(Invoice $invoice): bool { $ok = $invoice->save(); return $ok; } }');
        expect(new OwnershipCacheMeta($project->root)->getHash())->toBe($beforeHash);

        file_put_contents($project->root.'/app/Features/Billing/Models/Invoice.php', $modelMutate);
        $warmModelFail = $runStan();
        expect($warmModelFail->getExitCode())->not->toBe(0)
            ->and($warmModelFail->getOutput().$warmModelFail->getErrorOutput())->toContain('architecture.writeOwner');

        file_put_contents($project->root.'/app/Features/Billing/Models/Invoice.php', $modelHelperCall);
        expect($runStan()->getExitCode())->toBe(0);

        file_put_contents($project->root.'/app/Features/Billing/Support/TouchHelper.php', $helperRef);
        $warmHelperFail = $runStan();
        expect($warmHelperFail->getExitCode())->not->toBe(0)
            ->and($warmHelperFail->getOutput().$warmHelperFail->getErrorOutput())->toContain('architecture.writeOwner');

        file_put_contents($project->root.'/app/Features/Billing/Support/TouchHelper.php', $helperVal);
        file_put_contents($project->root.'/app/Features/Billing/Models/Invoice.php', $modelBase);
        expect($runStan()->getExitCode())->toBe(0);

        $manifestPath = $project->root.'/app/Features/Billing/feature.json';
        $manifest = (string) file_get_contents($manifestPath);
        file_put_contents($manifestPath, '{"schema":1,"name":"Billing","owns":{}}');
        $warmRevoked = $runStan();
        expect($warmRevoked->getExitCode())->not->toBe(0)
            ->and($warmRevoked->getOutput().$warmRevoked->getErrorOutput())->toContain('architecture.writeOwner', 'table:invoices', 'no declared owner');
        file_put_contents($manifestPath, $manifest);
        expect($runStan()->getExitCode())->toBe(0);
    });

    duneFixture([
        'composer.json' => json_encode(['name' => 'example/app', 'autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR),
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\SaveA","App\\\\Features\\\\Billing\\\\Actions\\\\SaveB","App\\\\Features\\\\Billing\\\\Actions\\\\SaveC","App\\\\Features\\\\Billing\\\\Actions\\\\SaveD","App\\\\Features\\\\Billing\\\\Actions\\\\SaveQbRef","App\\\\Features\\\\Billing\\\\Actions\\\\SaveOk"]}}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider {}',
        'app/Features/Billing/Models/RefArray.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class RefArray extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function leak(): void { [&$target] = $this->touches; $target = "account"; } }',
        'app/Features/Billing/Models/RefList.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class RefList extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function leak(): void { list(&$target) = $this->touches; $target = "account"; } }',
        'app/Features/Billing/Models/RefNested.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class RefNested extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function leak(): void { [[&$target]] = $this->touches; $target = "account"; } }',
        'app/Features/Billing/Models/RefForeach.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class RefForeach extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function leak(): void { foreach ($this->touches as [&$target]) { $target = "account"; } } }',
        'app/Features/Billing/Models/ValRead.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class ValRead extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function firstTouch(): ?string { [$first] = $this->touches; return $first; } }',
        'app/Features/Billing/Actions/SaveA.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\RefArray; final readonly class SaveA { public function handle(RefArray $m): bool { return $m->save(); } }',
        'app/Features/Billing/Actions/SaveB.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\RefList; final readonly class SaveB { public function handle(RefList $m): bool { return $m->save(); } }',
        'app/Features/Billing/Actions/SaveC.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\RefNested; final readonly class SaveC { public function handle(RefNested $m): bool { return $m->save(); } }',
        'app/Features/Billing/Actions/SaveD.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\RefForeach; final readonly class SaveD { public function handle(RefForeach $m): bool { return $m->save(); } }',
        'app/Features/Billing/Actions/SaveQbRef.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class SaveQbRef { public function handle(Builder $qb): void { [&$target] = $qb->from; $target = "other"; } }',
        'app/Features/Billing/Actions/SaveOk.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\ValRead; final readonly class SaveOk { public function handle(ValRead $m): bool { return $m->save(); } }',
    ], function (Project $project): void {
        $stan = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--no-progress', '--error-format=json', 'app'], $project->root);
        new Installer($project)->install();
        $stan->run();
        $report = json_decode($stan->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($stan->getExitCode())->not->toBe(0)
            ->and(array_keys($report['files'] ?? []))->toContain(
                $project->root.'/app/Features/Billing/Actions/SaveA.php',
                $project->root.'/app/Features/Billing/Actions/SaveB.php',
                $project->root.'/app/Features/Billing/Actions/SaveC.php',
                $project->root.'/app/Features/Billing/Actions/SaveD.php',
                $project->root.'/app/Features/Billing/Actions/SaveQbRef.php',
            )->not->toContain($project->root.'/app/Features/Billing/Actions/SaveOk.php');
    });
});

it('matches Laravel 13.45 resource middleware, duplicate keys, method filters, and transitive trait reachability', function (): void {
    duneFixture(duneApp([
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Support/InnerTrait.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Support; trait InnerTrait { public static function reset(): void { self::unguard(); } }',
        'packages/ledger/src/Support/OuterUnusedTrait.php' => '<?php declare(strict_types=1); namespace Example\\Ledger\\Support; trait OuterUnusedTrait { use InnerTrait; }',
        'app/Features/Billing/Routes/bad_dyn_for_strip.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; $methods = ["show"]; Route::middleware("guard")->prefix("b")->name("b.")->group(function () use ($methods): void { Route::resource("items", "C", ["middleware_for" => ["show" => ["spare"]], "excluded_middleware_for" => ["show" => ["guard"]]])->only("show")->middlewareFor($methods, ["guard"]); });',
        'app/Features/Billing/Routes/bad_scalar_mw_for.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["middleware" => "spare"])->middlewareFor("show", "other"); });',
        'app/Features/Billing/Routes/bad_without_for_one_arg.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->withoutMiddlewareFor(null); });',
        'app/Features/Billing/Routes/bad_mw_for_one_arg.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->middlewareFor(null); });',
        'app/Features/Billing/Routes/bad_regular_null_mw.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::get("/x", ["uses" => "C@show", "middleware" => null]); });',
        'app/Features/Billing/Routes/ok_dyn_for_spare.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; $methods = ["show"]; Route::middleware("guard")->prefix("b")->name("b.")->group(function () use ($methods): void { Route::resource("items", "C", ["excluded_middleware_for" => ["show" => ["guard"]]])->only("show")->middlewareFor($methods, ["spare"]); });',
        'app/Features/Billing/Routes/ok_dup_excl_reg.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::get("/x", ["uses" => "C@show", "excluded_middleware" => [[]], "excluded_middleware" => ["spare"]]); });',
        'app/Features/Billing/Routes/ok_dup_excl_res.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["excluded_middleware" => [[]], "excluded_middleware" => ["spare"]])->only("show"); });',
        'app/Features/Billing/Routes/ok_regular_empty_mw.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::get("/x", ["uses" => "C@show", "middleware" => []]); });',
        'app/Features/Billing/Routes/ok_only_array_extra.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->withoutMiddlewareFor("index", "guard")->only(["show"], "index"); });',
        'app/Features/Billing/Routes/ok_except_array_extra.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->withoutMiddlewareFor("show", "guard")->only("index", "show")->except(["show"], "index"); });',
        'app/Features/Billing/Routes/ok_only_null.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->withoutMiddlewareFor("show", "guard")->only(null); });',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->toContain(
            'InnerTrait.php:1 [banned-footgun]',
            'InnerTrait.php:1 [package-host]',
            'bad_dyn_for_strip.php:1 [route-group]',
            'bad_scalar_mw_for.php:1 [route-group]',
            'bad_without_for_one_arg.php:1 [route-group]',
            'bad_mw_for_one_arg.php:1 [route-group]',
            'bad_regular_null_mw.php:1 [route-group]',
        )->not->toContain(
            'ok_dyn_for_spare.php',
            'ok_dup_excl_reg.php',
            'ok_dup_excl_res.php',
            'ok_regular_empty_mw.php',
            'ok_only_array_extra.php',
            'ok_except_array_extra.php',
            'ok_only_null.php',
        );

        mkdir($project->root.'/packages/ledger/src/Services', 0775, true);
        file_put_contents($project->root.'/packages/ledger/src/Services/HostUser.php', '<?php declare(strict_types=1); namespace Example\\Ledger\\Services; use Example\\Ledger\\Support\\OuterUnusedTrait; final class HostUser { use OuterUnusedTrait; }');
        expect(implode("\n", new Architecture($project)->check()))->not->toContain('InnerTrait.php');

        file_put_contents($project->root.'/packages/ledger/src/Services/HostUser.php', '<?php declare(strict_types=1); namespace Example\\Ledger\\Services; use Example\\Ledger\\Support\\OuterUnusedTrait; use Illuminate\\Database\\Eloquent\\Model; final class HostUser extends Model { use OuterUnusedTrait; protected $table = "items"; }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('InnerTrait.php:1 [banned-footgun]');
    });
});

it('detects model table aliases, sibling subclass mutations, classmap/PSR-4 vendor scans, numeric spread route filters, and SQL named bindings', function (): void {
    expect(SqlSafety::isProvablyReadOnly('SELECT CAST(:comment AS text) AS label'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('SELECT :set::text, :update, :delete, :into'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('COMMENT ON TABLE invoices IS :comment'))->toBeFalse()
        ->and(SqlSafety::isSchemaMutation('COMMENT ON TABLE invoices IS :comment'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('DELETE FROM invoices WHERE id = :id'))->toBeFalse();

    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\SaveAliased","App\\\\Features\\\\Billing\\\\Actions\\\\SaveSafeDyn"],"table:tags":["App\\\\Features\\\\Billing\\\\Actions\\\\SiblingHijack"]}}',
        'app/Features/Billing/Models/AliasedInvoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class AliasedInvoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; public function prepare(): void { $invoice = $this; [$invoice->table] = ["foreign"]; } }',
        'app/Features/Billing/Models/TargetInvoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class TargetInvoice extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "invoices"; }',
        'app/Features/Billing/Models/SiblingModel.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class SiblingModel extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "tags"; public function hijack(TargetInvoice $invoice): void { $invoice->table = "foreign"; } }',
        'app/Features/Billing/Actions/SaveAliased.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\AliasedInvoice; final readonly class SaveAliased { public function handle(AliasedInvoice $invoice): bool { return $invoice->save(); } }',
        'app/Features/Billing/Actions/SiblingHijack.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\SiblingModel; use App\\Features\\Billing\\Models\\TargetInvoice; final readonly class SiblingHijack { public function handle(SiblingModel $sibling, TargetInvoice $invoice): void { $sibling->hijack($invoice); } }',
        'app/Features/Billing/Actions/SaveSafeDyn.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use App\\Features\\Billing\\Models\\TargetInvoice; final readonly class SaveSafeDyn { public function handle(TargetInvoice $invoice, string $col): bool { $invoice->$col = "ok"; return $invoice->save(); } }',
        'app/Features/Billing/Queries/ReadNamedParam.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Support\\Facades\\DB; final readonly class ReadNamedParam { public function run(): void { DB::select("SELECT CAST(:comment AS text) AS label", ["comment" => "ready"]); } }',
        'app/Features/Billing/Queries/BadCommentParam.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Queries; use Illuminate\\Support\\Facades\\DB; final readonly class BadCommentParam { public function run(): void { DB::select("COMMENT ON TABLE invoices IS :comment", ["comment" => "x"]); } }',
        'app/Features/Billing/Routes/spread_fluent.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C")->only([4 => "show", ...[4 => "index"]])->withoutMiddlewareFor("show", "guard"); });',
        'app/Features/Billing/Routes/spread_option.php' => '<?php declare(strict_types=1); use Illuminate\\Support\\Facades\\Route; Route::middleware("guard")->prefix("b")->name("b.")->group(function (): void { Route::resource("items", "C", ["only" => [4 => "show", ...[4 => "index"]]])->withoutMiddlewareFor("show", "guard"); });',
    ]), function (Project $project): void {
        $archErrors = implode("\n", new Architecture($project)->check());
        expect($archErrors)->toContain('spread_fluent.php:1 [route-group]', 'spread_option.php:1 [route-group]');

        new Installer($project)->install();
        $stan = new Process([
            PHP_BINARY,
            dirname(__DIR__).'/vendor/bin/phpstan',
            'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json',
            '--no-progress',
            'app/Features/Billing/Models',
            'app/Features/Billing/Actions/SaveAliased.php',
            'app/Features/Billing/Actions/SaveSafeDyn.php',
            'app/Features/Billing/Queries/ReadNamedParam.php',
            'app/Features/Billing/Queries/BadCommentParam.php',
        ], $project->root);
        $stan->run();
        $report = json_decode($stan->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        expect($stan->getExitCode())->not->toBe(0)
            ->and($files)->toHaveKey($project->root.'/app/Features/Billing/Models/SiblingModel.php')
            ->and($files)->toHaveKey($project->root.'/app/Features/Billing/Actions/SaveAliased.php')
            ->and($files)->toHaveKey($project->root.'/app/Features/Billing/Queries/BadCommentParam.php')
            ->and($files)->not->toHaveKey($project->root.'/app/Features/Billing/Actions/SaveSafeDyn.php')
            ->and($files)->not->toHaveKey($project->root.'/app/Features/Billing/Queries/ReadNamedParam.php');
    });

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

it('allows target-preserving eager loading in when(), SQL comment columns, and literal DB::raw() inside selectExpression()', function (): void {
    expect(SqlSafety::isProvablyReadOnly('SELECT comment FROM reviews'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly('SELECT start, UPPER(comment) FROM reviews'))->toBeTrue()
        ->and(SqlSafety::isProvablyReadOnly("COMMENT ON TABLE reviews IS 'x'"))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly("EXPLAIN COMMENT ON TABLE reviews IS 'x'"))->toBeFalse()
        ->and(SqlSafety::isProvablyReadOnly('START TRANSACTION'))->toBeFalse();

    duneFixture(duneApp([
        'app/Features/Billing/Queries/SafeEagerRead.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Queries;

use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\DB;

final readonly class SafeEagerRead
{
    public function run(bool $includeAuthor): void
    {
        Invoice::query()->when($includeAuthor, fn ($query) => $query->with('author')->withCount('lines'))->get();
        DB::select('SELECT comment FROM reviews');
        Invoice::query()->selectExpression(DB::raw('UPPER(comment)'), 'normalized_comment')->get();
    }
}
PHP,
        'app/Features/Billing/Queries/BadExprAndScope.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Queries;

use App\Features\Billing\Models\Invoice;
use Illuminate\Support\Facades\DB;

final readonly class BadExprAndScope
{
    public function run(bool $flag, string $column): void
    {
        Invoice::query()->selectExpression(DB::raw($column), 'normalized_comment')->get();
        Invoice::query()->when($flag, fn ($q) => $q->withGlobalScope('s', fn () => null))->get();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $stan = new Process([
            PHP_BINARY,
            dirname(__DIR__).'/vendor/bin/phpstan',
            'analyse',
            '--configuration=.dune/phpstan.neon',
            '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json',
            '--no-progress',
            'app/Features/Billing/Models',
            'app/Features/Billing/Queries/SafeEagerRead.php',
            'app/Features/Billing/Queries/BadExprAndScope.php',
        ], $project->root);
        $stan->run();
        $report = json_decode($stan->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $files = $report['files'] ?? [];
        $badMessages = $files[$project->root.'/app/Features/Billing/Queries/BadExprAndScope.php']['messages'] ?? [];
        expect($stan->getExitCode())->not->toBe(0)
            ->and($files)->not->toHaveKey($project->root.'/app/Features/Billing/Queries/SafeEagerRead.php')
            ->and(array_column($badMessages, 'identifier'))->toContain('architecture.rawSql', 'architecture.writeOwner');
    });
});

it('rejects expression contract bypasses and unsafe SQL with precise architecture diagnostics', function (): void {
    $source = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Expression as SqlExpr;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;

class SubExpression extends SqlExpr {}
class OverrideExpression extends SqlExpr {
    public function getValue(Grammar $grammar): string { return '1'; }
}
class CustomExpression implements ExpressionContract {
    public function getValue(Grammar $grammar): string { return '1'; }
}
class CustomConnection extends PostgresConnection {
    public function raw($value) { return new SqlExpr('1'); }
}
final class Other {}
final class Probe {
    public function factory(): ExpressionContract { return new SqlExpr('1'); }
    /** @param class-string<Other> $other */
    public function run(string $dynamic, CustomConnection $connection, string $other): void {
        new SqlExpr('1');
        new \Illuminate\Database\Query\Expression('1');
        new class {};
        new $other;
        new SqlExpr($dynamic);
        new SubExpression('1');
        new OverrideExpression('1');
        new CustomExpression;
        new class implements ExpressionContract {
            public function getValue(Grammar $grammar): string { return '1'; }
        };
        $expression = SqlExpr::class;
        new $expression('1');
        new $expression($dynamic);
        $subclass = SubExpression::class;
        new $subclass('1');
        $connection->raw('1');
        DB::select($this->factory());
        DB::table('invoices')->whereRaw($this->factory());
        DB::table('invoices')->selectRaw($this->factory());
        DB::table('invoices')->orderByRaw($this->factory());
        DB::select("SELECT nextval('s')");
        DB::select('SELECT pg_catalog."setval"(?, ?)');
        DB::select('SELECT "pg_advisory_lock"(1)');
        DB::select("SELECT pg_notify('ch', 'p')");
        DB::table('invoices')->whereRaw("nextval('s') > 0");
        DB::table('invoices')->whereRaw('id = 1;');
        DB::table('invoices')->whereRaw('U&"\006eextval"(?) > 0');
        DB::select('SELECT "nextval", lo_get(1) FROM invoices');
        DB::table('invoices')->whereRaw('amount > ?', [100]);
        DB::raw('COUNT(*)');
    }
    /** @param class-string<ExpressionContract>|class-string<Other> $class */
    public function union(string $class): void {
        new $class;
    }
}
PHP;
    duneFixture(duneApp(['app/Features/Billing/Queries/Probe.php' => $source]), function (Project $project) use ($source): void {
        new Installer($project)->install();
        $file = 'app/Features/Billing/Queries/Probe.php';
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress', $file,
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/'.$file]['messages'] ?? [];
        $expected = [
            'new SqlExpr($dynamic);' => 'architecture.rawSql',
            "new SubExpression('1');" => 'architecture.rawSql',
            "new OverrideExpression('1');" => 'architecture.rawSql',
            'new CustomExpression;' => 'architecture.rawSql',
            'new class implements ExpressionContract {' => 'architecture.rawSql',
            'new $expression(\'1\');' => 'architecture.rawSql',
            'new $expression($dynamic);' => 'architecture.rawSql',
            'new $subclass(\'1\');' => 'architecture.rawSql',
            '$connection->raw(\'1\');' => 'architecture.rawSql',
            'DB::select($this->factory());' => 'architecture.rawSql',
            'DB::table(\'invoices\')->whereRaw($this->factory());' => 'architecture.rawSql',
            'DB::table(\'invoices\')->selectRaw($this->factory());' => 'architecture.rawSql',
            'DB::table(\'invoices\')->orderByRaw($this->factory());' => 'architecture.rawSql',
            'DB::select("SELECT nextval(\'s\')");' => 'architecture.writeOwner',
            'DB::select(\'SELECT pg_catalog."setval"(?, ?)\');' => 'architecture.writeOwner',
            'DB::select(\'SELECT "pg_advisory_lock"(1)\');' => 'architecture.writeOwner',
            'DB::select("SELECT pg_notify(\'ch\', \'p\')");' => 'architecture.writeOwner',
            'DB::table(\'invoices\')->whereRaw("nextval(\'s\') > 0");' => 'architecture.rawSql',
            'DB::table(\'invoices\')->whereRaw(\'id = 1;\');' => 'architecture.rawSql',
            'DB::table(\'invoices\')->whereRaw(\'U&"\006eextval"(?) > 0\');' => 'architecture.rawSql',
            'new $class;' => 'architecture.rawSql',
        ];
        $actual = [];
        foreach ($messages as $message) {
            if (str_starts_with($message['identifier'] ?? '', 'architecture.')) {
                $actual[$message['line']][] = $message['identifier'];
            }
        }
        $lines = explode("\n", $source);
        foreach ($lines as $index => $line) {
            $expectedIdentifier = $expected[trim($line)] ?? null;
            expect($actual[$index + 1] ?? [])->toBe($expectedIdentifier === null ? [] : [$expectedIdentifier]);
        }
    });
});

it('rejects conditional builder scope, override and macro collisions by diagnostic identifier', function (bool $macro): void {
    $source = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Queries;
use App\Features\Billing\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
class CustomBuilder extends Builder {
    public function where($column, $operator = null, $value = null, $boolean = 'and') { return $this; }
}
final class Probe {
    public function run(bool $flag, CustomBuilder $custom): void {
        Invoice::query()->when($flag, fn ($q) => $q->where('id', 1));
        Invoice::query()->when($flag, fn ($q) => $q->whereIn('id', [1]));
        Invoice::query()->when($flag, fn ($q) => $q->whereNull('id'));
        Invoice::query()->when($flag, fn ($q) => $q->orderByDesc('id'));
        Invoice::query()->when($flag, fn ($q) => $q->whereActive());
        Invoice::query()->when($flag, fn ($q) => $q->whereMagic());
        $custom->when($flag, fn ($q) => $q->where('id', 1));
        DB::table('invoices')->when($flag, fn ($q) => $q->whereIn('id', [1]))->update(['id' => 2]);
    }
}
PHP;
    $model = '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function scopeWhereActive(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder { return $query; } public function scopeWhereNull(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder { return $query; } }';
    $fixture = [
        'app/Features/Billing/Queries/Probe.php' => $source,
        'app/Features/Billing/Models/Invoice.php' => $model,
    ];
    if ($macro) {
        $fixture['app/Features/Billing/Queries/RegisterMacro.php'] = '<?php declare(strict_types=1); namespace App\Features\Billing\Queries; \Illuminate\Database\Eloquent\Builder::macro("whereIn", static fn () => null);';
    }
    duneFixture(duneApp($fixture), function (Project $project) use ($source, $macro): void {
        new Installer($project)->install();
        $file = 'app/Features/Billing/Queries/Probe.php';
        $process = new Process([
            PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse',
            '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php',
            '--error-format=json', '--no-progress', 'app/Features/Billing/Models', $file,
        ], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/'.$file]['messages'] ?? [];
        $actual = [];
        foreach ($messages as $message) {
            if (($message['identifier'] ?? null) === 'architecture.writeOwner') {
                $actual[$message['line']] = true;
            }
        }
        foreach (explode("\n", $source) as $index => $line) {
            $expected = str_contains($line, '->whereNull(') || str_contains($line, '->whereActive(')
                || str_contains($line, '->whereMagic(') || str_contains($line, '$custom->when(')
                || ($macro && str_contains($line, 'Invoice::query()->when($flag, fn ($q) => $q->whereIn('))
                || str_contains($line, "DB::table('invoices')->when(");
            expect(isset($actual[$index + 1]))->toBe($expected);
        }
    });
})->with([false, true]);

it('proves literal native Laravel container contract arguments without accepting unresolved or by-reference calls', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\SaveContainerModels"]}}',
        'app/Features/Billing/Support/ReadContract.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Support; interface ReadContract { public function render(string $value): string; }',
        'app/Features/Billing/Support/ReferenceContract.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Support; interface ReferenceContract { public function mutate(string &$value): void; }',
        'app/Features/Billing/Models/SafeContainerInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; use App\Features\Billing\Support\ReadContract; final class SafeContainerInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function render(string $field): string { return app(ReadContract::class)->render($this->{$field}); } }',
        'app/Features/Billing/Models/ReferenceContainerInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; use App\Features\Billing\Support\ReferenceContract; final class ReferenceContainerInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function mutate(string $field): void { \app(ReferenceContract::class)->mutate($this->{$field}); } }',
        'app/Features/Billing/Models/DynamicContainerInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models; final class DynamicContainerInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function render(string $field, string $contract): mixed { return \app($contract)->render($this->{$field}); } }',
        'app/Features/Billing/Models/Shadowed/ShadowedContainerInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Models\Shadowed; use App\Features\Billing\Support\ReadContract; function app(string $contract): object { return new class { public function render(mixed &$value): string { $value = "foreign"; return ""; } }; } final class ShadowedContainerInvoice extends \Illuminate\Database\Eloquent\Model { protected $table = "invoices"; public function render(string $field): mixed { return app(ReadContract::class)->render($this->{$field}); } }',
        'app/Features/Billing/Actions/SaveContainerModels.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Features\Billing\Actions;
use App\Features\Billing\Models\SafeContainerInvoice;
use App\Features\Billing\Models\ReferenceContainerInvoice;
use App\Features\Billing\Models\DynamicContainerInvoice;
use App\Features\Billing\Models\Shadowed\ShadowedContainerInvoice;
final readonly class SaveContainerModels {
    public function handle(SafeContainerInvoice $safe, ReferenceContainerInvoice $reference, DynamicContainerInvoice $dynamic, ShadowedContainerInvoice $shadowed): void {
        $safe->save();
        $reference->save();
        $dynamic->save();
        $shadowed->save();
    }
}
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app'], $project->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $messages = $report['files'][$project->root.'/app/Features/Billing/Actions/SaveContainerModels.php']['messages'] ?? [];
        $ownership = array_values(array_filter($messages, static fn (array $message): bool => $message['identifier'] === 'architecture.writeOwner'));
        expect(array_column($ownership, 'line'))->toBe([11, 12, 13]);
    });
});

it('publishes remediation guidance for every active Dune rule', function (): void {
    expect(array_keys(DiagnosticRules::POLICIES))->toEqualCanonicalizing(array_keys(Architecture::RULES));
    foreach (DiagnosticRules::POLICIES as $policy) {
        expect($policy['remediation'])->not->toBeEmpty()
            ->and($policy['correct_example'])->not->toBeEmpty()
            ->and($policy['incorrect_example'])->not->toBeEmpty()
            ->and($policy['forbidden'])->not->toBeEmpty();
    }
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
                ['message' => 'Unregistered durable mutation of table:invoices. Caller: App\Features\Billing\Actions\Issue. table:invoices: owner App\Features\Billing; authorized writers: App\Features\Billing\Actions\Issue. Manifest: app/Features/Billing/feature.json.', 'line' => 3, 'identifier' => 'architecture.writeOwner'],
                ['message' => 'Unregistered durable mutation of an unresolved resource.', 'line' => 4, 'identifier' => 'architecture.writeOwner'],
            ]]],
            'errors' => [],
        ], JSON_THROW_ON_ERROR);
        $result = $diagnostics->phpstan($json, 1);
        expect($result['blockers'])->toBe([])
            ->and($result['findings'][0]['resources'][0]['owner']['writers'])->toBe(['App\Features\Billing\Actions\Issue'])
            ->and($result['findings'][0]['resolution'])->toBe('use_declared_writer')
            ->and($result['findings'][0]['resources'][0]['relationship'])->toBe('same_feature')
            ->and($result['findings'][1]['resources'])->toBe([])
            ->and($result['findings'][1]['resolution'])->toBe('ownership_proof_required');
        expect(fn () => $diagnostics->phpstan('{"files":[],"errors":[],"totals":{"errors":0,"file_errors":1}}', 1))->toThrow(RuntimeException::class);
        expect($diagnostics->phpstan('{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}', 1)['blockers'])->not->toBeEmpty()
            ->and($diagnostics->phpstan('{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}', 2)['blockers'])->not->toBeEmpty()
            ->and($diagnostics->phpstan('{"files":[],"errors":["analysis failure"],"totals":{"errors":1,"file_errors":0}}', 1)['blockers'])->toBe(['analysis failure'])
            ->and($diagnostics->phpstan($json, 0)['blockers'])->not->toBeEmpty();
    });
});

it('reports a blocked catalog without declaring architecture or ownership clean', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; abstract class Issue {}',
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

it('distinguishes foreign resource ownership from local writers and undeclared targets', function (): void {
    duneFixture(duneApp([
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping; final class FeatureServiceProvider extends \App\Platform\FeatureModule {}',
    ]), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $file = $project->root.'/app/Features/Shipping/Actions/Dispatch.php';
        $messages = [
            ['message' => 'Durable resource table:invoices belongs to App\Features\Billing. Delegate through its public API. Caller: App\Features\Shipping\Actions\Dispatch. table:invoices: owner App\Features\Billing; authorized writers: App\Features\Billing\Actions\Issue. Manifest: app/Features/Billing/feature.json.', 'line' => 5, 'identifier' => 'architecture.writeOwner'],
            ['message' => 'Unregistered durable mutation of table:missing. Caller: App\Features\Shipping\Actions\Dispatch. table:missing: no declared owner.', 'line' => 6, 'identifier' => 'architecture.writeOwner'],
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

it('delegates outside-feature writes through the owning public API and normalizes paths', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $file = $project->root.'/app/Platform/Bad.php';
        $message = ['message' => 'Unregistered durable mutation of table:invoices. Caller: App\Platform\Bad. table:invoices: owner App\Features\Billing; authorized writers: App\Features\Billing\Actions\Issue. Manifest: app/Features/Billing/feature.json. Delegate table:invoices through the owning feature public API.', 'line' => 7, 'identifier' => 'architecture.writeOwner'];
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
                ->and($finding['resolution'])->toBe('delegate_via_public_api');
        }
    });
});

it('preserves PHPStan crash details while blocking an invalid report', function (): void {
    duneFixture(duneApp([
        'vendor/bin/phpstan' => '<?php fwrite(STDERR, "simulated PHPStan fatal"); exit(2);',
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
        'vendor/bin/phpstan' => '<?php echo \'{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}\'; fwrite(STDERR, "analysis terminated"); exit(2);',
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
    $failure = new ProcessFailure('failure', '', 2, str_repeat('x', 5000)."\xFF".'tail', new RuntimeException('failure'));
    expect(strlen($failure->diagnosticDetail()))->toBeLessThan(4200)
        ->and(json_encode($failure->diagnosticDetail(), JSON_THROW_ON_ERROR))->toContain('tail');
});

it('keeps clean diagnostic stdout separate from successful PHPStan stderr warnings', function (): void {
    duneFixture(duneApp([
        'vendor/bin/phpstan' => '<?php echo \'{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}\'; fwrite(STDERR, "analysis warning");',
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
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]},"exports":["Models/Invoice.php","Concerns/FormatsInvoice.php"]}',
        'app/Features/Billing/Concerns/FormatsInvoice.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Concerns; trait FormatsInvoice {}',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping; final class FeatureServiceProvider extends \App\Platform\FeatureModule {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\Features\Shipping\Actions; use App\Features\Billing\Models\Invoice as Bill; use App\Features\Billing\Concerns\FormatsInvoice; class Ship { use FormatsInvoice; public function handle(Bill $invoice): void {} }',
        'packages/audit/composer.json' => '{"name":"example/audit","autoload":{"psr-4":{"Example\\\\Audit\\\\":"src/"}}}',
        'packages/audit/src/Features/Reports/feature.json' => '{"schema":1,"name":"Reports","owns":{},"exports":["Events/ReportReady.php"]}',
        'packages/audit/src/Features/Reports/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Audit\Features\Reports; final class FeatureModule implements \Example\Audit\Platform\FeatureModule {}',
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
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]},"exports":'.$exports.'}',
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
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]},"exports":["Models/Linked.php"]}',
    ]), function (Project $project): void {
        symlink($project->root.'/app/Features/Billing/Models/Invoice.php', $project->root.'/app/Features/Billing/Models/Linked.php');
        expect(fn () => new CatalogSet($project))->toThrow(RuntimeException::class, 'Missing or symlinked feature export');
    });
});

it('scopes duplicate logical resource names to explicit deployment domains', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"workspace":{"domains":{"app":[".","packages/common"],"ledger":["packages/ledger","packages/common"]}}}}}',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Ledger/feature.json' => '{"schema":1,"name":"Ledger","owns":{"table:invoices":["Example\\\\Ledger\\\\Features\\\\Ledger\\\\Actions\\\\Write"]}}',
        'packages/ledger/src/Features/Ledger/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Ledger; final class FeatureModule implements \Example\Ledger\Platform\FeatureModule {}',
        'packages/ledger/src/Features/Ledger/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Ledger\Actions; use Illuminate\Database\Connection; final readonly class Write { public function run(Connection $db): void { $db->table("invoices")->insert(["id" => 1]); } }',
        'packages/common/composer.json' => '{"name":"example/common","autoload":{"psr-4":{"Example\\\\Common\\\\":"src/"}}}',
        'packages/common/src/Features/Audit/feature.json' => '{"schema":1,"name":"Audit","owns":{"table:audit":["Example\\\\Common\\\\Features\\\\Audit\\\\Actions\\\\Write"]}}',
        'packages/common/src/Features/Audit/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Common\Features\Audit; final class FeatureModule implements \Example\Common\Platform\FeatureModule {}',
        'packages/common/src/Features/Audit/Actions/Write.php' => '<?php declare(strict_types=1); namespace Example\Common\Features\Audit\Actions; use Illuminate\Database\Connection; final readonly class Write { public function run(Connection $db): void { $db->table("invoices")->insert(["id" => 1]); } }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\Features\Billing\Actions; use Illuminate\Database\Connection; final readonly class Issue { public function run(Connection $db): void { $db->table("invoices")->insert(["id" => 1]); } }',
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
        $analysis = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'app/Features/Billing/Actions/Issue.php', 'packages/ledger/src/Features/Ledger/Actions/Write.php', 'packages/common/src/Features/Audit/Actions/Write.php'], $project->root);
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
        'modules/ledger/config/bad.php' => '<?php use App\Features\Billing\Actions\Issue; use Illuminate\Database\Query\Builder; return static function (Builder $query): void { $query->from("invoices")->delete(); };',
    ]), function (Project $project): void {
        expect($project->auxiliaryPath('modules/ledger/config/bad.php'))->toBe('config/bad.php')
            ->and(implode("\n", new Architecture($project)->check()))->toContain('[package-host]', '[feature-private]');

        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/vendor/bin/phpstan', 'analyse', '--configuration=.dune/phpstan.neon', '--autoload-file='.dirname(__DIR__).'/vendor/autoload.php', '--error-format=json', '--no-progress', 'modules/ledger/config/bad.php'], $project->root);
        $process->run();
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'not permitted in root route, configuration or bootstrap');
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
        'app/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{"table:invoices":["App\\\\Features\\\\Billing\\\\Actions\\\\Issue"]},"exports":["Models/Invoice.php"]}',
        'tests/BillingTest.php' => '<?php declare(strict_types=1);',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Features/Billing/feature.json' => '{"schema":1,"name":"Billing","owns":{}}',
        'packages/ledger/src/Features/Billing/FeatureModule.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Billing; final class FeatureModule implements \Example\Ledger\Platform\FeatureModule {}',
        'packages/ledger/src/Features/Billing/Api/Entry.php' => '<?php declare(strict_types=1); namespace Example\Ledger\Features\Billing\Api; final class Entry {}',
    ]), function (Project $project): void {
        $catalog = new CatalogSet($project);
        $context = $catalog->featureContext($project, 'app/Features/Billing');
        expect($context['member']['directory'])->toBe('.')
            ->and($context['owns'])->toBe(['table:invoices'])
            ->and($context['public_files'])->toBe(['app/Features/Billing/Api/InvoiceId.php', 'app/Features/Billing/Models/Invoice.php'])
            ->and($context['php_files'])->toContain('app/Features/Billing/Actions/Issue.php')
            ->and($context['member_test_root'])->toBe('tests')
            ->and($catalog->featureContext($project, 'packages/ledger/src/Features/Billing')['member']['package'])->toBe('example/ledger')
            ->and(fn () => $catalog->featureContext($project, 'Billing'))->toThrow(RuntimeException::class, 'Unknown feature ID')
            ->and(fn () => $catalog->featureContext($project, '../app/Features/Billing'))->toThrow(RuntimeException::class, 'Unknown feature ID');

        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'feature:context', 'app/Features/Billing'], $project->root);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe($context);
    });
});
