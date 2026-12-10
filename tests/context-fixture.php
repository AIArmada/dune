<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;
use AIArmada\Dune\Drivers\ProcessRunner;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;

$root = $argv[1] ?? throw new RuntimeException('Supply fixture directory.');
if (($argv[2] ?? '') === 'run') {
    require $root.'/vendor/autoload.php';
    require dirname(__DIR__).'/bin/analysis-autoload.php';

    if (new Architecture(new Project($root))->check() !== []) {
        throw new RuntimeException('Unexpected structural findings in the independent fixture.');
    }

    exit(new Runner($root, new ProcessRunner)->run(['analyse']));
}

function fixtureFile(string $root, string $path, string|array $content): void
{
    $file = $root.'/'.$path;
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0700, true);
    }
    file_put_contents($file, is_array($content) ? json_encode($content, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) : $content);
}

fixtureFile($root, 'composer.json', [
    'name' => 'example/workspace',
    'require-dev' => ['phpstan/phpstan' => '^2.4', 'nikic/php-parser' => '^5.10', 'symfony/process' => '^8.0'],
    'extra' => ['dune' => ['workspace' => ['members' => ['apps/first', 'apps/second'], 'domains' => ['first' => ['apps/first'], 'second' => ['apps/second']]]]],
]);
foreach (['first', 'second'] as $member) {
    $host = 'apps/'.$member;
    $table = 'invoices_'.$member;
    fixtureFile($root, $host.'/composer.json', [
        'name' => 'example/'.$member,
        'require' => ['illuminate/database' => '^13.46', 'nikic/php-parser' => '^5.10'],
        'autoload' => ['psr-4' => ['App\\' => 'app/']],
    ]);
    fixtureFile($root, $host.'/artisan', '<?php');
    fixtureFile($root, $host.'/app/Features/Billing/feature.json', ['schema' => 1, 'name' => 'Billing', 'owns' => ['table:'.$table], 'exports' => ['Models/Invoice.php']]);
    fixtureFile($root, $host.'/app/Features/Billing/Models/Invoice.php', '<?php namespace App\Features\Billing\Models; final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = '.var_export($table, true).'; }');
    fixtureFile($root, $host.'/app/Features/Billing/Actions/Save.php', '<?php namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; final class Save { public function run(Invoice $invoice): void { $invoice->save(); } }');
    fixtureFile($root, $host.'/app/Features/Shipping/feature.json', ['schema' => 1, 'name' => 'Shipping', 'owns' => []]);
    fixtureFile($root, $host.'/app/Features/Shipping/Actions/Read.php', '<?php namespace App\Features\Shipping\Actions; use App\Features\Billing\Models\Invoice; final class Read { public function run(Invoice $invoice): string { return $invoice->getTable(); } }');
}
fixtureFile($root, 'apps/second/app/Features/Shipping/Actions/Write.php', '<?php namespace App\Features\Shipping\Actions; use App\Features\Billing\Models\Invoice; final class Write { public function run(Invoice $invoice): void { $invoice->save(); } }');
