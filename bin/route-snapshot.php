<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Http\Kernel as HttpKernel;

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
        if (class_exists(ConsoleApplication::class)) {
            ConsoleApplication::starting(static function (ConsoleApplication $artisan): void {
                $app = $artisan->getLaravel();
                if ($app->bound(HttpKernel::class)) {
                    $app->make(HttpKernel::class);
                }
            });
        }
    } finally {
        $temporaryLoader?->unregister();
    }
})();
