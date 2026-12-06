<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;

it('fails cache verification when route identity changes and cleans temporary caches', function (): void {
    duneFixture(duneApp([
        'artisan' => '',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\\Platform; final class FeatureCatalog {}',
    ]), function (Project $project): void {
        $executor = new class implements ProcessExecutor
        {
            public array $commands = [];

            public array $cachePaths = [];

            private int $captures = 0;

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->commands[] = $command[2];
                if ($command[2] === 'config:cache') {
                    file_put_contents($environment['APP_CONFIG_CACHE'], 'test');
                }
                if ($command[2] === 'route:cache') {
                    file_put_contents($environment['APP_ROUTES_CACHE'], 'test');
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                $this->commands[] = $command[2];
                $this->cachePaths = array_values($environment);
                $this->captures++;

                return json_encode([['method' => 'GET', 'uri' => $this->captures === 1 ? 'before' : 'after', 'middleware' => []]], JSON_THROW_ON_ERROR);
            }
        };
        expect(new Runner($project->root, $executor)->run(['cache:check']))->toBe(1)
            ->and($executor->commands)->toBe(['route:list', 'platform:cache', 'config:cache', 'route:cache', 'route:list', 'platform:clear']);
        foreach ($executor->cachePaths as $path) {
            expect(file_exists($path))->toBeFalse();
        }
    });
});

it('cleans isolated caches on exceptions without clearing an untouched platform cache', function (bool $failBeforeCache): void {
    duneFixture(duneApp([
        'artisan' => '',
        'app/Platform/FeatureCatalog.php' => '<?php declare(strict_types=1); namespace App\Platform; final class FeatureCatalog {}',
    ]), function (Project $project) use ($failBeforeCache): void {
        $executor = new class($failBeforeCache) implements ProcessExecutor
        {
            public array $commands = [];

            public array $cachePaths = [];

            public function __construct(private readonly bool $failBeforeCache) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->commands[] = $command[2];
                if ($command[2] === 'platform:clear') {
                    throw new RuntimeException('Platform cleanup failed.');
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                $this->commands[] = $command[2];
                $this->cachePaths = array_values($environment);
                foreach ($this->cachePaths as $path) {
                    file_put_contents($path, 'test');
                }
                if ($this->failBeforeCache) {
                    throw new RuntimeException('Route capture failed.');
                }

                return '[]';
            }
        };
        expect(fn () => new Runner($project->root, $executor)->run(['cache:check']))
            ->toThrow(RuntimeException::class, $failBeforeCache ? 'Route capture failed.' : 'Platform cleanup failed.')
            ->and($executor->commands)->toBe($failBeforeCache ? ['route:list'] : ['route:list', 'platform:cache', 'config:cache', 'route:cache', 'route:list', 'platform:clear']);
        foreach ($executor->cachePaths as $path) {
            expect(file_exists($path))->toBeFalse();
        }
    });
})->with([true, false]);
