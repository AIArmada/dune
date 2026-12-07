<?php

declare(strict_types=1);

use AIArmada\Dune\RouteOriginProvider;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Http\Kernel as HttpKernel;

$envAutoload = getenv('DUNE_ROUTE_SNAPSHOT_AUTOLOAD');
if (is_string($envAutoload) && $envAutoload !== '' && is_file($envAutoload)) {
    $autoload = $envAutoload;
} else {
    $workingDirectory = getcwd();
    $root = is_string($workingDirectory)
        ? rtrim(str_replace('\\', '/', realpath($workingDirectory) ?: $workingDirectory), '/')
        : '';
    $autoload = $root !== '' ? $root.'/vendor/autoload.php' : '';
}

if ($autoload === '' || ! is_file($autoload)) {
    return;
}

require_once $autoload;

$originsFile = getenv('DUNE_ROUTE_ORIGINS_FILE');
if (is_string($originsFile) && $originsFile !== '') {
    $registerProviders = 'Illuminate\\Foundation\\Bootstrap\\RegisterProviders';
    if (class_exists($registerProviders) && is_callable([$registerProviders, 'merge']) && class_exists(RouteOriginProvider::class)) {
        [$registerProviders, 'merge']([RouteOriginProvider::class]);
    }
}

if (class_exists(ConsoleApplication::class)) {
    ConsoleApplication::starting(static function (ConsoleApplication $artisan) use ($originsFile): void {
        $app = $artisan->getLaravel();
        if ($app->bound(HttpKernel::class)) {
            $app->make(HttpKernel::class);
        }
        if (is_string($originsFile) && $originsFile !== '' && $app->bound('router') && class_exists(RouteOriginProvider::class)) {
            $router = $app->make('router');
            if (is_object($router)) {
                RouteOriginProvider::writeOrigins($router, $originsFile);
            }
        }
    });
}
