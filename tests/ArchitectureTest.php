<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;
use AIArmada\Dune\Installer;
use AIArmada\Dune\JsonDocument;
use AIArmada\Dune\OwnershipCacheMeta;
use AIArmada\Dune\OwnershipRule;
use AIArmada\Dune\Project;
use AIArmada\Dune\Scaffolder;
use Psr\Http\Message\ResponseInterface;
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
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice { protected $table = "invoices"; }',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public string $id) {} }',
    ], $extra);
}

it('accepts valid feature boundaries and ownership', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
    });
});

it('rejects private cross-feature dependencies, mutable contracts and undeclared tables', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice { protected $table = "other"; }',
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; use Illuminate\\Http\\Request; class InvoiceId { public Request $request; }',
        'app/Features/Shipping/feature.json' => '{"schema":1,"name":"Shipping","owns":{}}',
        'app/Features/Shipping/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule {}',
        'app/Features/Shipping/Actions/Ship.php' => '<?php declare(strict_types=1); namespace App\\Features\\Shipping\\Actions; use App\\Features\\Billing\\Models\\Invoice; final readonly class Ship { public function run(Invoice $invoice): void { sleep(1); } }',
    ]), function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[feature-private]', '[api-shape]', '[api-leak]', '[model-table]', '[banned-footgun]');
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

it('rejects invalid platform dependencies, module boot, action shape and hygiene violations', function (): void {
    duneFixture(duneApp([
        'app/Platform/Registry.php' => '<?php declare(strict_types=1); namespace App\\Platform; use App\\Features\\Billing\\Actions\\Issue; final class Registry {}',
        'app/Features/Billing/FeatureServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing; final class FeatureServiceProvider extends \\App\\Platform\\FeatureModule { public function boot(): void {} }',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; class Issue { public function run(): void { /* narration */ env("X"); resolve("Y"); /* @phpstan-ignore-next-line */ } }',
        'app/Features/Billing/Actions/Wrong.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Other {}',
    ]), function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[layer-direction]', '[manifest]', '[action-shape]', '[comment-hygiene]', '[banned-footgun]', '[no-suppression]', '[namespace-path]');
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

it('rejects weak types, package models without explicit tables and hidden source in cache directories', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Models/Record.php' => '<?php declare(strict_types=1); namespace Example\\Library\\Models; final class Record {}',
        'src/Cache/Bad.php' => '<?php namespace Example\\Library\\Cache; final class Bad { public function run(): void { var_dump("debug"); } }',
    ], function (Project $project): void {
        $result = implode("\n", new Architecture($project)->check());
        expect($result)->toContain('[model-table]', '[strict-types]', '[banned-footgun]');
    });
});

it('permits package models with explicit literal tables or a configuration-backed getter', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Models/Record.php' => '<?php declare(strict_types=1); namespace Example\\Library\\Models; final class Record { protected $table = "records"; }',
        'src/Models/Other.php' => '<?php declare(strict_types=1); namespace Example\\Library\\Models; final class Other { public function getTable(): string { return (string) config("library.table"); } }',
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
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice { protected $table = "invoices"; public function getTable(): string { return "other"; } }',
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
            'Response.php:1 [api-leak]',
            ResponseInterface::class,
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
        'packages/billing/src/Features/Ledger/Api/Balance.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger\\Api; final readonly class Balance {}',
        'packages/billing/src/Features/Ledger/Actions/Adjust.php' => '<?php declare(strict_types=1); namespace Example\\Billing\\Features\\Ledger\\Actions; final readonly class Adjust {}',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Example\\Billing\\Features\\Ledger\\Api\\Balance; final readonly class Issue { public function run(Balance $balance): void {} }',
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
            ->and($process->getOutput())->toContain('architecture.writeOwner', 'belongs to', 'not permitted in root route, configuration or bootstrap');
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

it('rejects mutable boundary objects but permits immutable date values', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Api/InvoiceId.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\DateTimeImmutable $date, public \\Carbon\\CarbonImmutable $carbon) {} }',
    ]), function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        file_put_contents($project->root.'/app/Features/Billing/Api/InvoiceId.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; final readonly class InvoiceId { public function __construct(public \\DateTimeInterface $date, public \\Carbon\\Carbon $carbon, public \\ArrayObject $metadata) {} }');
        $errors = new Architecture($project)->check();
        expect($errors)->toHaveCount(3)
            ->and(implode("\n", $errors))->toContain('[api-leak]', 'immutable boundary value');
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
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; final class Invoice { protected $table = "invoices"; protected $guarded = []; }',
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
        expect($workflow)->toContain('php vendor/bin/dune ci:prepare', 'DUNE_POSTGRES_CONTAINER: ${{ job.services.postgres.id }}', 'DUNE_TEST_PROCESSES: ${{ vars.DUNE_TEST_PROCESSES', 'image: postgres:19', 'DB_CONNECTION: pgsql', 'extensions: pdo_pgsql', 'SHOW server_version_num', '!== 19', "php-version: '8.5'", 'php vendor/bin/dune doctor', 'run: composer ci', 'Generate disposable application key', "DB_DATABASE: 'dune'")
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
        'app/Features/Billing/Models/Base.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; abstract class Base { protected $guarded = []; }',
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
        'database/migrations/2026_01_01_000000_create_state.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\ConnectionInterface; return static function (ConnectionInterface $db): void { $db->statement("CREATE TYPE state AS ENUM (\'active\')"); };',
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

it('enforces strict scalar types and prohibited debug helpers throughout auxiliary production files', function (): void {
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
        expect($errors)->toContain('config/bad.php:1 [strict-types]', 'routes/web.php:1 [banned-footgun]', 'bootstrap/app.php:1 [strict-types]', 'bootstrap/app.php:1 [banned-footgun]', 'database/migrations/2026_01_01_000000_create_invoices.php:1 [strict-types]', 'Billing/Database/Migrations/2026_01_01_000000_create_lines.php:1 [strict-types]', 'packages/ledger/config/bad.php:1 [strict-types]')
            ->not->toContain('ExampleTest.php', 'Ledger.php');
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

it('accepts contract annotations and manifest-backed feature configuration without permitting suppressions', function (): void {
    duneFixture(duneApp([
        'app/Features/Billing/Config/billing.php' => '<?php declare(strict_types=1); return ["enabled" => env("BILLING_ENABLED")];',
        'app/Features/Billing/Actions/Issue.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; /** @phpstan-type Payload array{id: int} */ final readonly class Issue { /** @throws \\RuntimeException */ public function handle(): void {} }',
        'app/Features/Billing/Models/Invoice.php' => '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Models; /** @mixin \\Illuminate\\Database\\Eloquent\\Builder */ final class Invoice { /** @use \\Illuminate\\Database\\Eloquent\\Factories\\HasFactory<\\Database\\Factories\\InvoiceFactory> */ protected $table = "invoices"; }',
    ]), function (Project $project): void {
        $errors = implode("\n", new Architecture($project)->check());
        expect($errors)->not->toContain('[comment-hygiene]', '[banned-footgun]');
        file_put_contents($project->root.'/app/Features/Billing/Actions/Issue.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; final readonly class Issue { /** @throws \\RuntimeException @phpstan-ignore-next-line */ public function handle(): void { env("BILLING_ENABLED"); } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[no-suppression]', '[banned-footgun]');
    });
});

it('generates shallow event checkout with credentials disabled', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $workflow = new Installer($project)->managedFiles()['.github/workflows/dune.yml'];
        expect($workflow)->toContain("uses: actions/checkout@v6\n        with:\n          persist-credentials: false")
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
        'database/migrations/2026_01_01_000000_seed_initial.php' => '<?php declare(strict_types=1); use Illuminate\\Database\\ConnectionInterface; return static function (ConnectionInterface $db): void { $db->table("invoices")->insert(["id" => 1]); };',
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
        'src/Features/Ledger/Models/Entry.php' => '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry { public function getTable(): string { return match(config("ledger.table", "entries")) { "entries" => "entries", "custom_entries" => "custom_entries", default => throw new \RuntimeException("Undeclared table") }; } }',
    ];
    duneFixture($files, function (Project $project): void {
        expect(new Architecture($project)->check())->toBe([]);
        $file = $project->root.'/src/Features/Ledger/Models/Entry.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry { protected $table = "entries"; public function setTable($table) { return $this; } }');
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
        file_put_contents($file, $original);
        file_put_contents($file, str_replace('"custom_entries" => "custom_entries"', '"custom_entries" => "foreign_entries"', (string) file_get_contents($file)));
        expect(implode("\n", new Architecture($project)->check()))->toContain('[model-table]');
        file_put_contents($file, '<?php declare(strict_types=1); namespace Example\Library\Features\Ledger\Models; final class Entry { public function getTable(): string { return config("ledger.table", "entries"); } }');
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
        expect(implode("\n", new Architecture($project)->check()))->toContain('host/config/example.php:1 [strict-types]');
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
