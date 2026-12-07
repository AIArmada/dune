<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\RouteOriginProvider;
use AIArmada\Dune\RouteSnapshot;
use AIArmada\Dune\Runner;
use AIArmada\Dune\Scaffolder;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Http\Controllers\HealthCheck;
use Illuminate\Routing\Router;
use Symfony\Component\Process\Process;

it('fails cache verification when route identity changes and cleans temporary caches', function (): void {
    duneFixture(duneApp([
        'artisan' => '',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\\Platform; final class FeatureCatalog {}',
    ]), function (Project $project): void {
        $executor = new class implements ProcessExecutor
        {
            public array $commands = [];

            public bool $preflightChecked = false;

            public array $cachePaths = [];

            private int $captures = 0;

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->commands[] = $command[2];
                foreach (['platform:cache' => 'APP_PLATFORM_CACHE', 'config:cache' => 'APP_CONFIG_CACHE', 'route:cache' => 'APP_ROUTES_CACHE'] as $artisan => $key) {
                    if ($command[2] === $artisan) {
                        file_put_contents($environment[$key], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    $this->preflightChecked = true;

                    return $environment['APP_PLATFORM_CACHE'];
                }
                $this->commands[] = $command[2];
                $this->cachePaths = array_values($environment);
                $this->captures++;

                return json_encode([['method' => 'GET', 'uri' => $this->captures === 1 ? 'before' : 'after', 'middleware' => []]], JSON_THROW_ON_ERROR);
            }
        };
        expect(new Runner($project->root, $executor)->run(['cache:check']))->toBe(1)
            ->and($executor->preflightChecked)->toBeTrue()
            ->and($executor->commands)->toBe(['route:list', 'platform:cache', 'config:cache', 'route:cache', 'route:list', 'platform:clear']);
        foreach ($executor->cachePaths as $path) {
            expect(file_exists($path))->toBeFalse();
        }
    });
});

it('cleans isolated caches on exceptions without masking primary errors or clearing untouched caches', function (string $scenario): void {
    duneFixture(duneApp([
        'artisan' => '',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\Platform; final class FeatureCatalog {}',
    ]), function (Project $project) use ($scenario): void {
        $executor = new class($scenario) implements ProcessExecutor
        {
            public array $commands = [];

            public array $cachePaths = [];

            public function __construct(private readonly string $scenario) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->commands[] = $command[2];
                if ($command[2] === 'platform:cache') {
                    file_put_contents($environment['APP_PLATFORM_CACHE'], 'test');
                }
                if ($command[2] === 'config:cache') {
                    if ($this->scenario === 'config-and-cleanup-fail') {
                        throw new RuntimeException('Primary config failure.');
                    }
                    file_put_contents($environment['APP_CONFIG_CACHE'], 'test');
                }
                if ($command[2] === 'platform:clear') {
                    throw new RuntimeException('Platform cleanup failed.');
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    return $environment['APP_PLATFORM_CACHE'];
                }
                $this->commands[] = $command[2];
                $this->cachePaths = array_values($environment);
                if ($this->scenario === 'capture-fails') {
                    foreach ($this->cachePaths as $path) {
                        file_put_contents($path, 'test');
                    }
                    throw new RuntimeException('Route capture failed.');
                }

                return '[]';
            }
        };
        $expectedMessage = match ($scenario) {
            'capture-fails' => 'Route capture failed.',
            'config-and-cleanup-fail' => 'Primary config failure.',
            default => 'Platform cleanup failed.',
        };
        $expectedCommands = match ($scenario) {
            'capture-fails' => ['route:list'],
            'config-and-cleanup-fail' => ['route:list', 'platform:cache', 'config:cache', 'platform:clear'],
            default => ['route:list', 'platform:cache', 'config:cache', 'route:list', 'platform:clear'],
        };
        expect(fn () => new Runner($project->root, $executor)->run(['cache:check']))
            ->toThrow(RuntimeException::class, $expectedMessage)
            ->and($executor->commands)->toBe($expectedCommands);
        foreach ($executor->cachePaths as $path) {
            expect(file_exists($path))->toBeFalse();
        }
    });
})->with(['capture-fails', 'cleanup-only-fails', 'config-and-cleanup-fail']);

it('skips route caching for zero-route apps, preserves existing live caches, and rejects legacy FeatureCatalog before execution', function (): void {
    duneFixture(duneApp([
        'composer.json' => json_encode([
            'name' => 'example/app',
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
        ], JSON_THROW_ON_ERROR),
        'bootstrap/cache/platform.php' => '<?php return ["live" => "platform"];',
        'bootstrap/cache/config.php' => '<?php return ["live" => "config"];',
        'bootstrap/cache/routes-v7.php' => '<?php return ["live" => "routes"];',
        'artisan' => <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);
$command = $_SERVER['argv'][1] ?? '';
if ($command === 'route:list') {
    echo "[]\n";
    exit(0);
}
if ($command === 'platform:cache') {
    file_put_contents(getenv('APP_PLATFORM_CACHE'), "<?php return ['cached' => true];\n");
    exit(0);
}
if ($command === 'config:cache') {
    file_put_contents(getenv('APP_CONFIG_CACHE'), "<?php return ['cached' => true];\n");
    exit(0);
}
if ($command === 'platform:clear') {
    if (is_file(getenv('APP_PLATFORM_CACHE'))) {
        unlink(getenv('APP_PLATFORM_CACHE'));
    }
    exit(0);
}
exit(1);
PHP,
    ]), function (Project $project): void {
        mkdir($project->root.'/vendor');
        $scaffolder = new Scaffolder($project);
        $scaffolder->plan($scaffolder->platform('app', true), true);
        file_put_contents($project->root.'/vendor/autoload.php', "<?php\nrequire ".var_export(dirname(__DIR__).'/vendor/autoload.php', true).";\nrequire_once ".var_export($project->root.'/app/Platform/FeatureCatalog.php', true).";\n");

        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'cache:check'], $project->root);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($result)->toMatchArray(['same' => true, 'routesCached' => false])
            ->and(file_get_contents($project->root.'/bootstrap/cache/platform.php'))->toBe('<?php return ["live" => "platform"];')
            ->and(file_get_contents($project->root.'/bootstrap/cache/config.php'))->toBe('<?php return ["live" => "config"];')
            ->and(file_get_contents($project->root.'/bootstrap/cache/routes-v7.php'))->toBe('<?php return ["live" => "routes"];');

        $sibling = dirname($project->root).'/sibling-cwd-'.bin2hex(random_bytes(4));
        mkdir($sibling, 0775, true);
        try {
            $pathProbe = new Process(
                [PHP_BINARY, '-r', 'require '.var_export($project->root.'/vendor/autoload.php', true).'; echo App\\Platform\\FeatureCatalog::cachePath('.var_export($project->root, true).');'],
                $sibling,
                ['APP_PLATFORM_CACHE' => 'bootstrap/cache/custom.php'],
            );
            $pathProbe->mustRun();
            expect($pathProbe->getOutput())->toBe($project->root.'/bootstrap/cache/custom.php');

            if (DIRECTORY_SEPARATOR === '/') {
                $winDriveProbe = new Process(
                    [PHP_BINARY, '-r', 'require '.var_export($project->root.'/vendor/autoload.php', true).'; echo App\\Platform\\FeatureCatalog::cachePath('.var_export($project->root, true).');'],
                    $sibling,
                    ['APP_PLATFORM_CACHE' => 'C:/platform.php'],
                );
                $winDriveProbe->mustRun();
                expect($winDriveProbe->getOutput())->toBe($project->root.'/C:/platform.php');
            }
        } finally {
            @rmdir($sibling);
        }

        file_put_contents($project->root.'/app/Platform/FeatureCatalog.php', '<?php declare(strict_types=1); namespace App\Platform; final class FeatureCatalog { public static function cachePath(string $root): string { return $root."/bootstrap/cache/platform.php"; } }');
        $executor = new class implements ProcessExecutor
        {
            public array $executed = [];

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->executed[] = $command;

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    return $directory.'/bootstrap/cache/platform.php';
                }

                return '[]';
            }
        };
        expect(fn () => new Runner($project->root, $executor)->run(['cache:check']))
            ->toThrow(RuntimeException::class, 'does not support APP_PLATFORM_CACHE isolation')
            ->and($executor->executed)->toBe([]);
    });
});

it('captures expanded middleware with -vv, rejects empty feature middleware, and cleans bracketed TMPDIR paths', function (): void {
    duneFixture(duneApp([
        'artisan' => '',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\Platform; final class FeatureCatalog {}',
    ]), function (Project $project): void {
        $executor = new class implements ProcessExecutor
        {
            public array $routeListCommand = [];

            private int $call = 0;

            public function execute(array $command, string $directory, array $environment): int
            {
                foreach (['platform:cache' => 'APP_PLATFORM_CACHE', 'config:cache' => 'APP_CONFIG_CACHE', 'route:cache' => 'APP_ROUTES_CACHE'] as $artisan => $key) {
                    if ($command[2] === $artisan) {
                        file_put_contents($environment[$key], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    return $environment['APP_PLATFORM_CACHE'];
                }
                $this->routeListCommand = $command;
                $this->call++;
                if ($this->call <= 2) {
                    return json_encode([['method' => 'GET', 'uri' => 'billing', 'action' => 'App\Features\Billing\EntryPoints\Http\ShowController', 'middleware' => []]], JSON_THROW_ON_ERROR);
                }

                return json_encode([
                    ['method' => 'GET', 'uri' => 'up', 'action' => 'Closure', 'path' => null, 'vendor' => false, 'middleware' => []],
                    ['method' => 'GET', 'uri' => 'billing', 'action' => 'Closure', 'path' => 'app/Features/Billing/Routes/web.php:5', 'vendor' => false, 'middleware' => ['web']],
                ], JSON_THROW_ON_ERROR);
            }
        };

        $runner = new Runner($project->root, $executor);
        expect($runner->run(['cache:check']))->toBe(1)
            ->and($executor->routeListCommand)->toContain('--json', '-vv');

        $sharedControllerExecutor = new class implements ProcessExecutor
        {
            public function execute(array $command, string $directory, array $environment): int
            {
                foreach (['platform:cache' => 'APP_PLATFORM_CACHE', 'config:cache' => 'APP_CONFIG_CACHE', 'route:cache' => 'APP_ROUTES_CACHE'] as $artisan => $key) {
                    if ($command[2] === $artisan) {
                        file_put_contents($environment[$key], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    return $environment['APP_PLATFORM_CACHE'];
                }

                return json_encode([
                    ['method' => 'GET|HEAD', 'uri' => 'shared', 'action' => 'App\Shared\SharedController@show', 'path' => null, 'middleware' => []],
                ], JSON_THROW_ON_ERROR);
            }
        };
        expect(new Runner($project->root, $sharedControllerExecutor)->run(['cache:check']))->toBe(1);

        $vendorRedirectExecutor = new class implements ProcessExecutor
        {
            public function execute(array $command, string $directory, array $environment): int
            {
                foreach (['platform:cache' => 'APP_PLATFORM_CACHE', 'config:cache' => 'APP_CONFIG_CACHE', 'route:cache' => 'APP_ROUTES_CACHE'] as $artisan => $key) {
                    if ($command[2] === $artisan) {
                        file_put_contents($environment[$key], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    return $environment['APP_PLATFORM_CACHE'];
                }

                return json_encode([
                    ['method' => 'ANY', 'uri' => 'package-shortcut', 'action' => 'Illuminate\Routing\RedirectController', 'path' => null, 'middleware' => []],
                ], JSON_THROW_ON_ERROR);
            }
        };
        expect(new Runner($project->root, $vendorRedirectExecutor)->run(['cache:check']))->toBe(0);

        $bracketTmp = $project->root.'/cache[fixture]';
        mkdir($bracketTmp, 0700);
        $previousTmp = getenv('TMPDIR');
        putenv('TMPDIR='.$bracketTmp);
        try {
            expect($runner->run(['cache:check']))->toBe(0);
            expect(array_values(array_diff(scandir($bracketTmp) ?: [], ['.', '..'])))->toBe([]);
        } finally {
            putenv($previousTmp === false ? 'TMPDIR' : 'TMPDIR='.$previousTmp);
        }
    });
});

it('detects empty middleware in routes files, sibling monorepo packages, and project shortcut redirects while allowing health and vendor routes', function (): void {
    $raw = json_encode([
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'web-closure', 'name' => 'web.closure', 'action' => 'Closure', 'path' => 'routes/web.php:5', 'vendor' => false, 'middleware' => []],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'pkg-closure', 'name' => 'pkg.closure', 'action' => 'Closure', 'path' => 'tmp/mono/packages/pkg/src/routes.php:9', 'vendor' => false, 'middleware' => []],
        ['domain' => null, 'method' => 'ANY', 'uri' => 'feature-redirect', 'name' => 'feature.redirect', 'action' => 'Illuminate\\Routing\\RedirectController', 'path' => null, 'vendor' => false, 'middleware' => []],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'web-view', 'name' => 'web.view', 'action' => 'Illuminate\\Routing\\ViewController', 'path' => null, 'vendor' => false, 'middleware' => []],
        ['domain' => null, 'method' => 'ANY', 'uri' => 'vendor-redirect', 'name' => 'vendor.redirect', 'action' => 'Illuminate\\Routing\\RedirectController', 'path' => null, 'vendor' => false, 'middleware' => []],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'up', 'name' => null, 'action' => 'Illuminate\\Foundation\\Http\\Controllers\\HealthCheck', 'path' => null, 'vendor' => false, 'middleware' => []],
    ], JSON_THROW_ON_ERROR);
    $origins = [
        json_encode([null, 'ANY', 'feature-redirect', 'feature.redirect'], JSON_THROW_ON_ERROR) => [['registration' => '/tmp/mono/apps/web/app/Platform/PlatformServiceProvider.php', 'handler' => '']],
        json_encode([null, 'GET|HEAD', 'web-view', 'web.view'], JSON_THROW_ON_ERROR) => [['registration' => '/tmp/mono/apps/web/app/Providers/RouteServiceProvider.php', 'handler' => '']],
        json_encode([null, 'ANY', 'vendor-redirect', 'vendor.redirect'], JSON_THROW_ON_ERROR) => [['registration' => '/tmp/mono/vendor/acme/pkg/src/PkgServiceProvider.php', 'handler' => '']],
        json_encode([null, 'GET|HEAD', 'up', null], JSON_THROW_ON_ERROR) => [['registration' => RouteOriginProvider::ROUTE_SERVICE_PROVIDER_ORIGIN, 'handler' => '/vendor/laravel/framework/src/Illuminate/Foundation/Http/Controllers/HealthCheck.php']],
    ];
    $empty = RouteSnapshot::emptyFeatureMiddlewareRoutes(
        $raw,
        ['App\\', 'Acme\\Pkg\\'],
        ['app/', 'routes/', 'tmp/mono/packages/pkg/src/', '/tmp/mono/apps/web/app/'],
        $origins,
    );
    expect($empty)->toBe([
        'GET|HEAD web-closure',
        'GET|HEAD pkg-closure',
        'ANY feature-redirect',
        'GET|HEAD web-view',
    ]);

    duneFixture([
        'composer.json' => json_encode([
            'name' => 'example/mono',
            'autoload' => ['psr-4' => ['Example\\Pkg\\' => 'packages/pkg/src/']],
            'extra' => ['dune' => ['application' => 'demo']],
        ], JSON_THROW_ON_ERROR),
        'packages/pkg/composer.json' => json_encode([
            'name' => 'example/pkg',
            'autoload' => ['psr-4' => ['Example\\Pkg\\' => 'src/']],
        ], JSON_THROW_ON_ERROR),
        'packages/pkg/src/routes.php' => '<?php',
        'demo/composer.json' => json_encode([
            'name' => 'example/web',
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
        ], JSON_THROW_ON_ERROR),
        'demo/app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\\Platform; final class FeatureCatalog {}',
        'demo/routes/web.php' => '<?php',
        'demo/artisan' => '',
    ], function (Project $project): void {
        $executor = new readonly class($project) implements ProcessExecutor
        {
            public function __construct(private Project $project) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                foreach (['platform:cache' => 'APP_PLATFORM_CACHE', 'config:cache' => 'APP_CONFIG_CACHE', 'route:cache' => 'APP_ROUTES_CACHE'] as $artisan => $key) {
                    if ($command[2] === $artisan) {
                        file_put_contents($environment[$key], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                if (($command[1] ?? null) === '-r') {
                    return $environment['APP_PLATFORM_CACHE'];
                }
                $pkgClosure = ltrim($this->project->root, '/').'/packages/pkg/src/routes.php:4';

                return json_encode([
                    ['method' => 'GET|HEAD', 'uri' => 'sibling', 'action' => 'Closure', 'path' => $pkgClosure, 'vendor' => false, 'middleware' => []],
                ], JSON_THROW_ON_ERROR);
            }
        };
        expect(new Runner($project->root, $executor)->run(['cache:check']))->toBe(1);
    });
});

it('defers autoload.files until artisan runs and captures actual project registration paths while sparing vendor closures', function (): void {
    duneFixture(duneApp([
        'bootstrap/app.php' => '<?php declare(strict_types=1); return new stdClass;',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\\Platform; final class FeatureCatalog {}',
        'routes/web.php' => '<?php $router->get("redirect", \Illuminate\Routing\RedirectController::class)->name("redirect"); $router->get("up", \Illuminate\Foundation\Http\Controllers\HealthCheck::class);',
        'vendor/probe/routes.php' => '<?php $router->get("vendor-probe", static fn (): string => "ok")->name("vendor.probe");',
        'artisan' => <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);
define('LARAVEL_START', microtime(true));
require __DIR__.'/vendor/autoload.php';
$command = $_SERVER['argv'][1] ?? '';
if ($command === 'route:list') {
    echo "[]\n";
    exit(0);
}
if ($command === 'platform:cache') {
    file_put_contents(getenv('APP_PLATFORM_CACHE'), "<?php return [];\n");
    exit(0);
}
if ($command === 'config:cache') {
    file_put_contents(getenv('APP_CONFIG_CACHE'), "<?php return [];\n");
    exit(0);
}
exit(1);
PHP,
    ]), function (Project $project): void {
        mkdir($project->root.'/vendor/composer', 0775, true);
        file_put_contents(
            $project->root.'/vendor/composer/ClassLoader.php',
            file_get_contents(dirname(__DIR__).'/vendor/composer/ClassLoader.php'),
        );
        file_put_contents(
            $project->root.'/vendor/composer/autoload_psr4.php',
            '<?php return ["AIArmada\\\\Dune\\\\" => ['.var_export(dirname(__DIR__).'/src', true).'], "App\\\\" => ['.var_export($project->root.'/app', true).']];',
        );
        file_put_contents($project->root.'/vendor/composer/autoload_namespaces.php', '<?php return [];');
        file_put_contents($project->root.'/vendor/composer/autoload_classmap.php', '<?php return [];');
        file_put_contents(
            $project->root.'/vendor/autoload.php',
            "<?php\nif (! defined('LARAVEL_START')) { throw new RuntimeException('LARAVEL_START must be defined before autoload.files'); }\nrequire ".var_export(dirname(__DIR__).'/vendor/autoload.php', true).";\n",
        );

        $snapshotProcess = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'routes:snapshot'], $project->root);
        $snapshotProcess->mustRun();
        expect($snapshotProcess->getExitCode())->toBe(0);

        $app = new Container;
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        new RouteOriginProvider($app)->register();
        require $project->root.'/routes/web.php';
        require $project->root.'/vendor/probe/routes.php';

        $originsFile = $project->root.'/origins.json';
        RouteOriginProvider::writeOrigins($router, $originsFile);
        $raw = json_encode([
            ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'redirect', 'name' => 'redirect', 'action' => 'Illuminate\Routing\RedirectController', 'path' => null, 'middleware' => []],
            ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'vendor-probe', 'name' => 'vendor.probe', 'action' => 'Closure', 'path' => 'vendor/probe/routes.php:1', 'vendor' => true, 'middleware' => []],
            ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'up', 'name' => null, 'action' => HealthCheck::class, 'path' => null, 'vendor' => true, 'middleware' => []],
        ], JSON_THROW_ON_ERROR);
        $origins = RouteSnapshot::readOrigins($originsFile, RouteSnapshot::decode($raw));
        $redirect = RouteSnapshot::provenanceSignature(null, 'GET|HEAD', 'redirect', 'redirect');
        $vendor = RouteSnapshot::provenanceSignature(null, 'GET|HEAD', 'vendor-probe', 'vendor.probe');
        expect($origins[$redirect])->toBe([['registration' => $project->root.'/routes/web.php', 'handler' => '']])
            ->and($origins[$vendor])->toBe([['registration' => $project->root.'/vendor/probe/routes.php', 'handler' => $project->root.'/vendor/probe/routes.php']])
            ->and(RouteSnapshot::emptyFeatureMiddlewareRoutes($raw, ['App\\'], ['routes/', $project->root.'/routes/'], $origins))
            ->toBe(['GET|HEAD redirect', 'GET|HEAD up']);
    });
});

it('requires complete readable route provenance from an instrumented cache check', function (string $scenario): void {
    duneFixture(duneApp([
        'artisan' => '',
        'bootstrap/app.php' => '<?php declare(strict_types=1);',
        'vendor/autoload.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project) use ($scenario): void {
        $executor = new class($scenario) implements ProcessExecutor
        {
            public array $executed = [];

            public function __construct(private readonly string $scenario) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->executed[] = $command;
                if (($command[2] ?? null) === 'config:cache') {
                    file_put_contents($environment['APP_CONFIG_CACHE'], 'test');
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                expect($command)->toContain('-d');
                $path = $environment['DUNE_ROUTE_ORIGINS_FILE'] ?? null;
                if ($path !== null) {
                    $signature = RouteSnapshot::provenanceSignature(null, 'GET|HEAD', 'orders', null);
                    $entry = ['registration' => $directory.'/routes/web.php', 'handler' => ''];
                    $data = match ($this->scenario) {
                        'invalid-json' => '{',
                        'invalid-entry' => json_encode(['schema' => 1, 'routes' => [$signature => [['registration' => 1, 'handler' => '']]]], JSON_THROW_ON_ERROR),
                        'unresolved' => json_encode(['schema' => 1, 'routes' => [$signature => [['registration' => '', 'handler' => '']]]], JSON_THROW_ON_ERROR),
                        'surplus' => json_encode(['schema' => 1, 'routes' => [$signature => [$entry, $entry]]], JSON_THROW_ON_ERROR),
                        default => '{"schema":1,"routes":{}}',
                    };
                    if ($this->scenario === 'symlink') {
                        file_put_contents($path.'.target', $data);
                        symlink($path.'.target', $path);
                    } elseif ($this->scenario !== 'missing') {
                        file_put_contents($path, $data);
                    }
                }

                return $this->scenario === 'valid-empty' ? '[]' : '[{"method":"GET|HEAD","uri":"orders","middleware":["web"]}]';
            }
        };
        $runner = new Runner($project->root, $executor);
        if ($scenario === 'valid-empty') {
            expect($runner->run(['cache:check']))->toBe(0);
        } else {
            expect(fn () => $runner->run(['cache:check']))->toThrow(RuntimeException::class)
                ->and($executor->executed)->toBe([]);
        }
    });
})->with(['missing', 'symlink', 'invalid-json', 'invalid-entry', 'unresolved', 'surplus', 'empty', 'valid-empty']);
