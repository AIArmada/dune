<?php

declare(strict_types=1);

use AIArmada\Dune\RouteOriginProvider;
use AIArmada\Dune\RouteSnapshot;
use Composer\Autoload\ClassLoader;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;

(static function (): void {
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

    $originsFile = getenv('DUNE_ROUTE_ORIGINS_FILE');
    $vendorDir = dirname($autoload);
    $classLoaderFile = $vendorDir.'/composer/ClassLoader.php';
    $temporaryLoader = null;

    if (is_file($classLoaderFile)) {
        require_once $classLoaderFile;
        if (class_exists(ClassLoader::class)) {
            $temporaryLoader = new ClassLoader;
            $loadMap = static fn (string $file): mixed => is_file($file) ? require $file : null;
            foreach (['/composer/autoload_psr4.php' => true, '/composer/autoload_namespaces.php' => false] as $mapFile => $isPsr4) {
                $map = $loadMap($vendorDir.$mapFile);
                if (! is_array($map)) {
                    continue;
                }
                foreach ($map as $prefix => $paths) {
                    if (! is_string($prefix)) {
                        continue;
                    }
                    if (is_string($paths)) {
                        $normalized = $paths;
                    } elseif (is_array($paths)) {
                        $normalized = array_values(array_filter($paths, is_string(...)));
                    } else {
                        continue;
                    }
                    if ($isPsr4) {
                        $temporaryLoader->setPsr4($prefix, $normalized);
                    } else {
                        $temporaryLoader->set($prefix, $normalized);
                    }
                }
            }
            $classMap = $loadMap($vendorDir.'/composer/autoload_classmap.php');
            if (is_array($classMap)) {
                /** @var array<class-string, string> $validClassMap */
                $validClassMap = array_filter($classMap, is_string(...));
                $temporaryLoader->addClassMap($validClassMap);
            }
            $temporaryLoader->register(false);
        }
    }

    if ($temporaryLoader === null) {
        require_once $autoload;
    }

    try {
        if (is_string($originsFile) && $originsFile !== '') {
            if (! class_exists(RouteSnapshot::class) && is_file(dirname(__DIR__).'/src/RouteSnapshot.php')) {
                require_once dirname(__DIR__).'/src/RouteSnapshot.php';
            }
            if (! class_exists(RouteOriginProvider::class) && is_file(dirname(__DIR__).'/src/RouteOriginProvider.php')) {
                require_once dirname(__DIR__).'/src/RouteOriginProvider.php';
            }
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
                    if ($router instanceof Router) {
                        RouteOriginProvider::writeOrigins($router, $originsFile);
                    }
                }
            });
        }
    } finally {
        $temporaryLoader?->unregister();
    }
})();
