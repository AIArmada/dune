<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use Symfony\Component\Process\Process;

it('compares native cached route identity and middleware without imposing middleware shape', function (string $scenario, int $expected): void {
    duneFixture(duneApp([
        'artisan' => '',
        'bootstrap/cache/config.php' => '<?php return ["live" => "config"];',
        'bootstrap/cache/routes-v7.php' => '<?php return ["live" => "routes"];',
    ]), function (Project $project) use ($scenario, $expected): void {
        $executor = new class($scenario) implements ProcessExecutor
        {
            public array $commands = [];

            public array $cachePaths = [];

            private int $captures = 0;

            public function __construct(private readonly string $scenario) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->commands[] = $command[2];
                foreach (['config:cache' => 'APP_CONFIG_CACHE', 'route:cache' => 'APP_ROUTES_CACHE'] as $artisan => $key) {
                    if ($command[2] === $artisan) {
                        file_put_contents($environment[$key], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                $this->commands[] = $command[2];
                $this->cachePaths = array_merge($this->cachePaths, array_values($environment));
                $this->captures++;
                expect($command)->toContain('--json', '-vv')
                    ->and($environment)->not->toHaveKey('APP_PLATFORM_CACHE');

                if ($this->scenario === 'empty') {
                    return '[]';
                }
                $route = ['method' => 'GET', 'uri' => 'billing', 'middleware' => []];
                if ($this->captures === 2 && $this->scenario === 'changed-uri') {
                    $route['uri'] = 'other';
                }
                if ($this->captures === 2 && $this->scenario === 'changed-middleware') {
                    $route['middleware'] = ['auth'];
                }

                return json_encode([$route], JSON_THROW_ON_ERROR);
            }
        };
        $bracketTmp = $project->root.'/cache[fixture]';
        mkdir($bracketTmp, 0700);
        $previousTmp = getenv('TMPDIR');
        putenv('TMPDIR='.$bracketTmp);
        try {
            expect(new Runner($project->root, $executor)->run(['cache:check']))->toBe($expected)
                ->and($executor->commands)->toBe($scenario === 'empty' ? ['route:list', 'config:cache', 'route:list'] : ['route:list', 'config:cache', 'route:cache', 'route:list'])
                ->and(file_get_contents($project->root.'/bootstrap/cache/config.php'))->toBe('<?php return ["live" => "config"];')
                ->and(file_get_contents($project->root.'/bootstrap/cache/routes-v7.php'))->toBe('<?php return ["live" => "routes"];')
                ->and(array_values(array_diff(scandir($bracketTmp) ?: [], ['.', '..'])))->toBe([]);
            foreach ($executor->cachePaths as $path) {
                expect(file_exists($path))->toBeFalse();
            }
        } finally {
            putenv($previousTmp === false ? 'TMPDIR' : 'TMPDIR='.$previousTmp);
        }
    });
})->with([
    ['unchanged', 0],
    ['empty', 0],
    ['changed-uri', 1],
    ['changed-middleware', 1],
]);

it('requires native cache artifacts and cleans temporary paths when verification throws', function (string $scenario, string $message): void {
    duneFixture(duneApp(['artisan' => '']), function (Project $project) use ($scenario, $message): void {
        $executor = new class($scenario) implements ProcessExecutor
        {
            public array $paths = [];

            public function __construct(private readonly string $scenario) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                if ($command[2] === 'config:cache') {
                    if ($this->scenario === 'config-fails') {
                        throw new RuntimeException('Primary config failure.');
                    }
                    if ($this->scenario !== 'missing-config') {
                        file_put_contents($environment['APP_CONFIG_CACHE'], 'test');
                    }
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                $this->paths = array_values($environment);
                if ($this->scenario === 'capture-fails') {
                    file_put_contents($environment['APP_SERVICES_CACHE'], 'test');
                    throw new RuntimeException('Route capture failed.');
                }

                return '[{"method":"GET","uri":"billing","middleware":[]}]';
            }
        };
        expect(fn () => new Runner($project->root, $executor)->run(['cache:check']))
            ->toThrow(RuntimeException::class, $message);
        foreach ($executor->paths as $path) {
            expect(file_exists($path))->toBeFalse()
                ->and(is_dir(dirname($path)))->toBeFalse();
        }
    });
})->with([
    ['capture-fails', 'Route capture failed.'],
    ['config-fails', 'Primary config failure.'],
    ['missing-config', 'Config cache verification did not write'],
    ['missing-route', 'Route cache verification did not write'],
]);

it('defers autoload.files until native artisan bootstrap', function (): void {
    duneFixture(duneApp([
        'bootstrap/app.php' => '<?php declare(strict_types=1); return new stdClass;',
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

    });
});

it('requires explicit runtime selection for multiple applications and uses the selected working directory', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","extra":{"dune":{"workspace":{"members":["apps/storefront","apps/backoffice"]}}}}',
        'apps/storefront/composer.json' => '{"name":"example/storefront","autoload":{"psr-4":{"Example\\\\Storefront\\\\":"app/"}}}',
        'apps/storefront/artisan' => '',
        'apps/storefront/app/Entry.php' => '<?php namespace Example\\Storefront; class Entry {}',
        'apps/backoffice/composer.json' => '{"name":"example/backoffice","autoload":{"psr-4":{"Example\\\\Backoffice\\\\":"app/"}}}',
        'apps/backoffice/artisan' => '',
        'packages/shared/composer.json' => '{"name":"example/shared","autoload":{"psr-4":{"Example\\\\Shared\\\\":"src/"}}}',
        'packages/shared/src/Entry.php' => '<?php namespace Example\Shared; class Entry {}',
        'apps/backoffice/app/Entry.php' => '<?php namespace Example\\Backoffice; class Entry {}',
    ], function (Project $project): void {
        $executor = new class implements ProcessExecutor
        {
            /** @var list<string> */
            public array $directories = [];

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->directories[] = $directory;

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                throw new RuntimeException('Unexpected capture');
            }
        };
        $runner = new Runner($project->root, $executor);
        expect($project->applicationDirectories())->toBe(['apps/backoffice', 'apps/storefront'])
            ->and(fn () => $runner->run(['routes:snapshot']))->toThrow(RuntimeException::class, 'Multiple Laravel applications')
            ->and(fn () => $runner->run(['routes:snapshot', '../storefront']))->toThrow(RuntimeException::class, 'Unknown Laravel application member')
            ->and(fn () => $runner->run(['routes:snapshot', 'packages/shared']))->toThrow(RuntimeException::class, 'Unknown Laravel application member')
            ->and($runner->run(['routes:snapshot', 'apps/storefront']))->toBe(0)
            ->and($runner->run(['routes:snapshot', 'apps/backoffice']))->toBe(0)
            ->and($executor->directories)->toBe([$project->root.'/apps/storefront', $project->root.'/apps/backoffice']);
    });
});
