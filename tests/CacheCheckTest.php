<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use AIArmada\Dune\Scaffolder;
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
