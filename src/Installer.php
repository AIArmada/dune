<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final readonly class Installer
{
    public function __construct(private Project $project) {}

    public function checkScript(): string
    {
        return $this->project->manifest()['name'] === 'aiarmada/dune'
            ? '@php bin/dune check'
            : '@php vendor/bin/dune check';
    }

    /** @return array<string, string> */
    public function managedFiles(): array
    {
        $root = $this->project->root;
        $manifest = $this->project->manifest();
        $requirements = $manifest['require'] ?? [];
        $dev = $manifest['require-dev'] ?? [];
        $laravel = is_file($root.'/artisan') || (is_array($dev) && isset($dev['orchestra/testbench'])) || (is_array($requirements) && isset($requirements['laravel/framework']));
        $stan = $laravel && ! is_file($root.'/vendor/phpstan/extension-installer/src/GeneratedConfig.php')
            ? "includes:\n    - ../vendor/larastan/larastan/extension.neon\n\n"
            : '';
        $stan .= "parameters:\n    level: 8\n    reportUnmatchedIgnoredErrors: true\n    ignoreErrors:\n        -\n            identifier: missingType.generics\n            reportUnmatched: false\n";
        $stan .= "\nservices:\n    -\n        class: AIArmada\\Dune\\OwnershipRule\n        arguments:\n            projectRoot: %currentWorkingDirectory%\n        tags:\n            - phpstan.rules.rule\n";
        $paths = array_map(static fn (string $path): string => '__DIR__.\'/../'.$path.'\'', $this->project->paths());
        $rector = "<?php\n\ndeclare(strict_types=1);\n\nuse Rector\\Config\\RectorConfig;\n\nreturn RectorConfig::configure()\n    ->withPaths([\n        ".implode(",\n        ", $paths).",\n    ])\n    ->withPhpSets();\n";
        $binary = $manifest['name'] === 'aiarmada/dune' ? 'bin/dune' : 'vendor/bin/dune';
        $workflow = "name: Dune\non: [push, pull_request]\npermissions:\n  contents: read\njobs:\n  dune:\n    runs-on: ubuntu-latest\n    steps:\n      - uses: actions/checkout@v4\n      - uses: shivammathur/setup-php@v2\n        with:\n          php-version: '8.4'\n          tools: composer:v2\n          coverage: none\n      - run: composer install --no-interaction --prefer-dist\n      - run: php ".$binary." ci\n";

        return ['.dune/phpstan.neon' => $stan, '.dune/rector.php' => $rector, '.github/workflows/dune.yml' => $workflow];
    }

    public function install(): void
    {
        $manifest = $this->project->manifest();
        $scripts = $manifest['scripts'] ?? [];
        if (! is_array($scripts)) {
            throw new RuntimeException('Invalid Composer scripts.');
        }
        $existing = $scripts['test'] ?? ['pest'];
        $existing = is_array($existing) ? $existing : [$existing];
        $scripts['dune:check'] = $this->checkScript();
        $scripts['test'] = ['@dune:check', ...array_values(array_filter($existing, static fn (mixed $script): bool => $script !== '@dune:check'))];
        $scripts['dune:ci'] = '@php '.($manifest['name'] === 'aiarmada/dune' ? 'bin/dune' : 'vendor/bin/dune').' ci';
        $manifest['scripts'] = $scripts;
        $this->write('composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach ($this->managedFiles() as $path => $content) {
            $this->write($path, $content);
        }
    }

    /** @return list<string> */
    public function drift(): array
    {
        $errors = [];
        $scripts = $this->project->manifest()['scripts'] ?? [];
        if (! is_array($scripts) || ($scripts['dune:check'] ?? null) !== $this->checkScript()) {
            $errors[] = 'composer.json: mandatory dune:check script changed or missing.';
        }
        $test = is_array($scripts) ? ($scripts['test'] ?? null) : null;
        if (! is_array($test) || ($test[0] ?? null) !== '@dune:check') {
            $errors[] = 'composer.json: test must begin with @dune:check.';
        }
        foreach ($this->managedFiles() as $path => $content) {
            if (! is_file($this->project->root.'/'.$path) || file_get_contents($this->project->root.'/'.$path) !== $content) {
                $errors[] = $path.': missing or modified managed configuration; run dune sync and review the diff.';
            }
        }

        return $errors;
    }

    private function write(string $path, string $content): void
    {
        $file = $this->project->root.'/'.$path;
        if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0775, true) && ! is_dir(dirname($file))) {
            throw new RuntimeException('Cannot create directory for '.$path);
        }
        if (file_put_contents($file, $content) === false) {
            throw new RuntimeException('Cannot write '.$path);
        }
    }
}
