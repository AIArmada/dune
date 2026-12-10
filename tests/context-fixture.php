<?php

declare(strict_types=1);

$root = $argv[1] ?? throw new RuntimeException('Supply fixture directory.');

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
    'require-dev' => ['aiarmada/dune' => 'dev-main'],
    'repositories' => [['type' => 'path', 'url' => dirname(__DIR__), 'options' => ['symlink' => false, 'versions' => ['aiarmada/dune' => 'dev-main']]]],
    'extra' => ['dune' => ['workspace' => ['members' => ['apps/first', 'apps/second'], 'domains' => ['first' => ['apps/first', 'packages/shared'], 'second' => ['apps/second', 'packages/shared']]]]],
]);
fixtureFile($root, 'packages/shared/composer.json', ['name' => 'example/shared', 'autoload' => ['psr-4' => ['Shared\\' => 'src/']]]);
fixtureFile($root, 'packages/shared/src/Feature.php', '<?php namespace Shared; final class Feature {}');
foreach (['first', 'second'] as $member) {
    $host = 'apps/'.$member;
    $table = 'invoices_'.$member;
    fixtureFile($root, $host.'/composer.json', [
        'name' => 'example/'.$member,
        'require' => ['php' => '^8.6', 'laravel/framework' => '^13.46.0', 'example/shared' => 'dev-main'],
        'repositories' => [['type' => 'path', 'url' => '../../packages/shared', 'options' => ['symlink' => true, 'versions' => ['example/shared' => 'dev-main']]]],
        'autoload' => ['psr-4' => ['App\\' => 'app/']],
    ]);
    fixtureFile($root, $host.'/artisan', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
PHP);
    fixtureFile($root, $host.'/bootstrap/app.php', <<<'PHP'
<?php
use Illuminate\Foundation\Application;
return Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php')->withMiddleware()->withExceptions()->create();
PHP);
    fixtureFile($root, $host.'/bootstrap/providers.php', '<?php return [];');
    fixtureFile($root, $host.'/routes/web.php', '<?php \\Illuminate\\Support\\Facades\\Route::get("/'.$member.'", static fn (): string => "'.$member.'")->name("'.$member.'.show");');
    foreach (['bootstrap/cache', 'config', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $directory) {
        mkdir($root.'/'.$host.'/'.$directory, 0700, true);
    }
    fixtureFile($root, $host.'/app/Features/Billing/feature.json', ['schema' => 1, 'name' => 'Billing', 'owns' => ['table:'.$table], 'exports' => ['Models/Invoice.php']]);
    fixtureFile($root, $host.'/app/Features/Billing/Models/Invoice.php', '<?php namespace App\Features\Billing\Models; final class Invoice extends \Illuminate\Database\Eloquent\Model { protected $table = '.var_export($table, true).'; }');
    fixtureFile($root, $host.'/app/Features/Billing/Actions/Save.php', '<?php namespace App\Features\Billing\Actions; use App\Features\Billing\Models\Invoice; final class Save { public function run(): void { (new Invoice)->save(); } }');
    fixtureFile($root, $host.'/app/Features/Shipping/feature.json', ['schema' => 1, 'name' => 'Shipping', 'owns' => []]);
    fixtureFile($root, $host.'/app/Features/Shipping/Actions/Read.php', '<?php namespace App\Features\Shipping\Actions; use App\Features\Billing\Models\Invoice; final class Read { public function run(Invoice $invoice): string { return $invoice->getTable(); } }');
}
fixtureFile($root, 'apps/second/app/Features/Shipping/Actions/Write.php', '<?php namespace App\Features\Shipping\Actions; use App\Features\Billing\Models\Invoice; final class Write { public function run(): void { (new Invoice)->save(); } }');
