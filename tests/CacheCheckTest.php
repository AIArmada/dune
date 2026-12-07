<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\RouteOriginProvider;
use AIArmada\Dune\RouteSnapshot;
use AIArmada\Dune\Runner;
use AIArmada\Dune\Scaffolder;
use Illuminate\Container\Container;
use Illuminate\Support\ServiceProvider;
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
        json_encode([null, 'ANY', 'feature-redirect', 'feature.redirect'], JSON_THROW_ON_ERROR) => ['/tmp/mono/apps/web/app/Platform/PlatformServiceProvider.php'],
        json_encode([null, 'GET|HEAD', 'web-view', 'web.view'], JSON_THROW_ON_ERROR) => [RouteOriginProvider::ROUTE_SERVICE_PROVIDER_ORIGIN],
        json_encode([null, 'ANY', 'vendor-redirect', 'vendor.redirect'], JSON_THROW_ON_ERROR) => ['/tmp/mono/vendor/acme/pkg/src/PkgServiceProvider.php'],
        json_encode([null, 'GET|HEAD', 'up', null], JSON_THROW_ON_ERROR) => [RouteOriginProvider::ROUTE_SERVICE_PROVIDER_ORIGIN],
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

it('defers autoload.files until artisan runs and attributes app booted callbacks while sparing vendor closures', function (): void {
    duneFixture(duneApp([
        'bootstrap/app.php' => '<?php declare(strict_types=1); return new stdClass;',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\\Platform; final class FeatureCatalog {}',
        'app/Providers/BootedProbeServiceProvider.php' => '<?php declare(strict_types=1); namespace App\\Providers; use Closure; use Illuminate\\Support\\ServiceProvider; final class BootedProbeServiceProvider extends ServiceProvider { public function __construct(mixed $app, private readonly Closure $makeRoute) { parent::__construct($app); } public function boot(): void { $app = $this->app; $make = $this->makeRoute; if (method_exists($app, "booted")) { $app->booted(static function (object $app) use ($make): void { $router = $app->make("router"); $router->add($make(["ANY"], "redirect", null, "redirect", "Illuminate\\\\Routing\\\\RedirectController")); }); } } }',
        'vendor/probe/routes.php' => '<?php return static fn (): string => "ok";',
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

        $vendorClosure = require $project->root.'/vendor/probe/routes.php';
        $router = new class
        {
            /** @var list<object> */
            public array $routes = [];

            public function add(object $route): void
            {
                $this->routes[] = $route;
            }

            /** @return list<object> */
            public function getRoutes(): array
            {
                return $this->routes;
            }
        };

        $makeRoute = static fn (array $methods, string $uri, ?string $domain, ?string $name, mixed $uses): object => new readonly class($methods, $uri, $domain, $name, $uses)
        {
            /** @param list<string> $methods */
            public function __construct(
                private array $methods,
                private string $uri,
                private ?string $domain,
                private ?string $name,
                private mixed $uses,
            ) {}

            /** @return list<string> */
            public function methods(): array
            {
                return $this->methods;
            }

            public function uri(): string
            {
                return $this->uri;
            }

            public function domain(): ?string
            {
                return $this->domain;
            }

            public function getName(): ?string
            {
                return $this->name;
            }

            public function getAction(string $key): mixed
            {
                return $key === 'uses' ? $this->uses : null;
            }
        };

        $app = new class extends Container
        {
            /** @var list<callable> */
            protected array $bootingCallbacks = [];

            /** @var list<callable> */
            protected array $bootedCallbacks = [];

            /** @var list<ServiceProvider> */
            public array $registeredProviders = [];

            /** @return list<ServiceProvider> */
            public function getProviders(ServiceProvider|string $provider): array
            {
                return $this->registeredProviders;
            }

            public function booting(callable $callback): void
            {
                $this->bootingCallbacks[] = $callback;
            }

            public function booted(callable $callback): void
            {
                $this->bootedCallbacks[] = $callback;
            }

            public function runBoot(): void
            {
                foreach ($this->bootingCallbacks as $callback) {
                    $callback($this);
                }
                foreach ($this->registeredProviders as $provider) {
                    $provider->callBootingCallbacks();
                    if (method_exists($provider, 'boot')) {
                        $provider->boot();
                    }
                    $provider->callBootedCallbacks();
                }
                $index = 0;
                while ($index < count($this->bootedCallbacks)) {
                    $this->bootedCallbacks[$index]($this);
                    $index++;
                }
            }
        };

        $app->instance('router', $router);

        require_once $project->root.'/app/Providers/BootedProbeServiceProvider.php';
        $appProviderClass = 'App\\Providers\\BootedProbeServiceProvider';
        /** @var ServiceProvider $appProvider */
        $appProvider = new $appProviderClass($app, $makeRoute);
        $vendorProvider = new class($app, $router, $vendorClosure, $makeRoute) extends ServiceProvider
        {
            public function __construct(Container $app, private readonly object $router, private readonly Closure $vendorClosure, private readonly Closure $makeRoute)
            {
                parent::__construct($app);
            }

            public function boot(): void
            {
                $this->router->add(($this->makeRoute)(['GET', 'HEAD'], 'vendor-probe', null, 'vendor.probe', $this->vendorClosure));
            }
        };
        $originProvider = new RouteOriginProvider($app);
        $app->registeredProviders = [$appProvider, $vendorProvider, $originProvider];
        $originProvider->register();
        $app->runBoot();

        $originsFile = $project->root.'/origins.json';
        RouteOriginProvider::writeOrigins($router, $originsFile);
        $origins = json_decode((string) file_get_contents($originsFile), true, 512, JSON_THROW_ON_ERROR);
        $raw = json_encode([
            ['domain' => null, 'method' => 'ANY', 'uri' => 'redirect', 'name' => 'redirect', 'action' => 'Illuminate\\Routing\\RedirectController', 'path' => null, 'middleware' => []],
            ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'vendor-probe', 'name' => 'vendor.probe', 'action' => 'Closure', 'path' => 'vendor/probe/routes.php:2', 'middleware' => []],
            ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'up', 'name' => 'generated::AbCdEfGhIjKlMnOp', 'action' => 'Illuminate\\Foundation\\Http\\Controllers\\HealthCheck', 'path' => null, 'middleware' => []],
        ], JSON_THROW_ON_ERROR);

        expect($origins[json_encode([null, 'ANY', 'redirect', 'redirect'], JSON_THROW_ON_ERROR)] ?? [])
            ->toBe([$project->root.'/app/Providers/BootedProbeServiceProvider.php'])
            ->and($origins[json_encode([null, 'GET|HEAD', 'vendor-probe', 'vendor.probe'], JSON_THROW_ON_ERROR)] ?? [])
            ->toBe([$project->root.'/vendor/probe/routes.php'])
            ->and(RouteSnapshot::emptyFeatureMiddlewareRoutes($raw, ['App\\'], ['app/', $project->root.'/app/'], $origins))
            ->toBe(['ANY redirect']);
    });
});
