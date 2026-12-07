<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$workingDirectory = getcwd() ?: throw new RuntimeException('Cannot determine working directory.');
$root = rtrim(str_replace('\\', '/', realpath($workingDirectory) ?: $workingDirectory), '/');
require_once $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
if ($app instanceof Application) {
    $resolveHttpKernel = static function () use ($app): void {
        if ($app->bound(HttpKernel::class)) {
            $app->make(HttpKernel::class);
        }
    };
    if (method_exists($app, 'isBooted') && $app->isBooted()) {
        $resolveHttpKernel();
    } else {
        $app->booted($resolveHttpKernel);
    }
}

$input = new ArgvInput(['artisan', 'route:list', '--json', '-vv']);
if (is_object($app) && method_exists($app, 'handleCommand')) {
    /** @var int $status */
    $status = $app->handleCommand($input);
    exit($status);
}

if ($app instanceof Application) {
    $console = $app->make(ConsoleKernel::class);
    $output = new ConsoleOutput;
    $status = $console->handle($input, $output);
    $console->terminate($input, $status);
    exit($status);
}

throw new RuntimeException('Unsupported Laravel application entrypoint.');
