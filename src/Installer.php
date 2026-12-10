<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RuntimeException;
use stdClass;

final readonly class Installer
{
    private const string TIMEOUT = 'Composer\\Config::disableProcessTimeout';

    private const array TEST_GATE = [self::TIMEOUT, '@dune:check', '@dune:tests'];

    private const array CI_GATE = [self::TIMEOUT, '@dune:ci'];

    public function __construct(private Project $project) {}

    public function binary(): string
    {
        return ($this->project->manifest()['name'] ?? null) === 'aiarmada/dune'
            ? 'bin/dune'
            : 'vendor/bin/dune';
    }

    /** @return array<string, string> */
    public function managedScripts(): array
    {
        $scripts = [];
        foreach (['check', 'tests', 'ci', 'ci:prepare', 'architecture', 'analyse', 'lint', 'format', 'refactor', 'doctor', 'sync', 'inventory', 'rules', 'coverage', 'verify:map', 'cache:check', 'routes:snapshot', 'routes:compare'] as $command) {
            $scripts['dune:'.$command] = '@php '.$this->binary().' '.$command;
        }

        return $scripts;
    }

    /** @return array<string, string> */
    public function managedFiles(): array
    {
        $manifest = $this->project->manifest();
        $requirements = $manifest['require'] ?? [];
        $dev = $manifest['require-dev'] ?? [];
        $laravel = $this->project->applicationDirectory() !== null || (is_array($dev) && isset($dev['orchestra/testbench'])) || (is_array($requirements) && isset($requirements['laravel/framework']));
        $stan = $laravel && ! $this->larastanAutomaticallyIncluded()
            ? "includes:\n    - ../vendor/larastan/larastan/extension.neon\n\n"
            : '';
        $stan .= "parameters:\n    level: 8\n    reportUnmatchedIgnoredErrors: true\n    ignoreErrors:\n        -\n            identifier: missingType.generics\n            reportUnmatched: false\n";
        $projectPaths = $this->project->qualityPaths();
        if ($laravel) {
            $configDirectories = $this->configurationDirectories($projectPaths);
            if ($configDirectories !== []) {
                $stan .= "    configDirectories:\n";
                foreach ($configDirectories as $path) {
                    $stan .= '        - '.json_encode('%currentWorkingDirectory%/'.$path, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
                }
            }
        }
        $stan .= "\nservices:\n    -\n        class: AIArmada\\Dune\\OwnershipRule\n        arguments:\n            projectRoot: %currentWorkingDirectory%\n        tags:\n            - phpstan.rules.rule\n";
        $stan .= "    -\n        class: AIArmada\\Dune\\OwnershipCacheMeta\n        arguments:\n            projectRoot: %currentWorkingDirectory%\n        tags:\n            - phpstan.resultCacheMetaExtension\n";
        $stan .= "    -\n        class: AIArmada\\Dune\\MethodCallableOwnershipRule\n        tags:\n            - phpstan.rules.rule\n";
        $stan .= "    -\n        class: AIArmada\\Dune\\StaticCallableOwnershipRule\n        tags:\n            - phpstan.rules.rule\n";
        $paths = array_map(static fn (string $path): string => '__DIR__.'.var_export('/../'.$path, true), $projectPaths);
        $rector = "<?php\n\ndeclare(strict_types=1);\n\nuse Rector\\Config\\RectorConfig;\n\nreturn RectorConfig::configure()\n    ->withPaths([\n        ".implode(",\n        ", $paths).",\n    ])\n    ->withPhpSets();\n";
        $cachePaths = [];
        foreach ($projectPaths as $path) {
            if (preg_match('~(^|/)bootstrap$~D', $path)) {
                $cachePaths[] = $path.'/cache';
            }
        }
        if ($cachePaths !== []) {
            $skip = array_map(static fn (string $path): string => '__DIR__.'.var_export('/../'.$path.'/*', true), $cachePaths);
            $rector = str_replace('    ->withPhpSets();', '    ->withSkip(['.implode(', ', $skip)."])\n    ->withPhpSets();", $rector);
        }
        $pint = json_encode(['preset' => 'laravel', 'exclude' => array_values(array_unique(['bootstrap/cache', 'storage/framework', ...$cachePaths]))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        $files = ['.dune/phpstan.neon' => $stan, '.dune/rector.php' => $rector, '.dune/pint.json' => $pint];
        if ($this->project->usesExternalCi()) {
            if ($this->project->hasSymlink('.github/workflows/dune.yml') || is_file($this->project->root.'/.github/workflows/dune.yml')) {
                throw new RuntimeException('External CI mode requires removing the managed .github/workflows/dune.yml workflow. Preserve consumer-owned workflows separately.');
            }

            return $files;
        }

        $binary = $this->binary();
        $events = $binary === 'bin/dune' ? "on:\n  push:\n    branches: [main]\n  pull_request:\n  workflow_dispatch:" : 'on: [push, pull_request]';
        $workflow = "name: Dune\n".$events."\npermissions:\n  contents: read\njobs:\n  dune:\n    runs-on: ubuntu-latest\n    timeout-minutes: 20\n    steps:\n      - uses: actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6\n        with:\n          persist-credentials: false\n      - uses: shivammathur/setup-php@eb7c497e18156a6bbabfef1d3a82760b9eda3962 # v2\n        with:\n          php-version: '8.6'\n          tools: composer:v2\n          coverage: none\n      - run: composer install --no-interaction --prefer-dist\n      - name: Prepare consumer CI services\n        run: php ".$binary." ci:prepare\n      - run: php ".$binary." doctor\n      - run: composer ci\n        env:\n          DUNE_TEST_PROCESSES: \${{ vars.DUNE_TEST_PROCESSES || '1' }}\n";

        if ($laravel) {
            $service = <<<'YAML'
    env:
      APP_ENV: testing
      CACHE_STORE: array
      SESSION_DRIVER: array
      QUEUE_CONNECTION: sync
      DB_CONNECTION: pgsql
      DB_URL: ''
      DB_HOST: 127.0.0.1
      DB_PORT: 5432
      DB_DATABASE: '__DUNE_DATABASE__'
      DB_USERNAME: dune
      DB_PASSWORD: dune-test
    services:
      postgres:
        image: postgres:19
        env:
          POSTGRES_DB: '__DUNE_DATABASE__'
          POSTGRES_USER: dune
          POSTGRES_PASSWORD: dune-test
        ports:
          - 5432:5432
        options: >-
          --health-cmd "pg_isready -U dune -d __DUNE_DATABASE__"
          --health-interval 5s
          --health-timeout 5s
          --health-retries 10
YAML;
            $verify = <<<'YAML'
      - name: Verify PostgreSQL major version
        run: >-
          php -r '$db = new PDO("pgsql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); $version = (int) $db->query("SHOW server_version_num")->fetchColumn(); if (intdiv($version, 10000) !== 19) { fwrite(STDERR, "Expected PostgreSQL 19\n"); exit(1); } echo "PostgreSQL ".$version.PHP_EOL;'
YAML;
            $database = new TestInventory($this->project)->ciDatabase();
            $service = str_replace('__DUNE_DATABASE__', $database, $service);
            $workflow = str_replace("    steps:\n", $service."\n    steps:\n", $workflow);
            $workflow = str_replace('        run: php '.$binary." ci:prepare\n", '        run: php '.$binary." ci:prepare\n        env:\n          DUNE_POSTGRES_CONTAINER: \${{ job.services.postgres.id }}\n", $workflow);
            $workflow = str_replace("          coverage: none\n", "          extensions: pdo_pgsql\n          coverage: none\n".$verify."\n", $workflow);
            if ($this->project->applicationDirectory() !== null) {
                $key = <<<'YAML'
      - name: Generate disposable application key
        run: php -r 'echo "APP_KEY=base64:".base64_encode(random_bytes(32)).PHP_EOL;' >> "$GITHUB_ENV"
YAML;
                $workflow = str_replace('      - run: composer install', $key."\n      - run: composer install", $workflow);
            }
        }

        if ($binary === 'bin/dune') {
            $workflow .= <<<'YAML'
  macos:
    runs-on: macos-latest
    timeout-minutes: 10
    steps:
      - uses: actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6
        with:
          persist-credentials: false
      - uses: shivammathur/setup-php@eb7c497e18156a6bbabfef1d3a82760b9eda3962 # v2
        with:
          php-version: '8.6'
          tools: composer:v2
          coverage: none
      - run: composer install --no-interaction --prefer-dist
      - run: vendor/bin/pest tests/ArchitectureTest.php --filter='previews native feature scaffolds|rejects a symlinked explicitly declared workspace member|accepts canonical nested host database mappings' --no-tia --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-risky
YAML;
            $workflow .= "\n";
        }

        return [...$files, '.github/workflows/dune.yml' => $workflow];
    }

    /**
     * @param  list<string>  $projectPaths
     * @return list<string>
     */
    private function configurationDirectories(array $projectPaths): array
    {
        $directories = array_values(array_filter($projectPaths, fn (string $path): bool => preg_match('~^config$~D', $this->project->auxiliaryPath($path)) === 1));
        foreach ($this->project->sources() as $source) {
            $featuresRoot = $this->project->root.'/'.$source['path'].'/Features';
            if (! is_dir($featuresRoot)) {
                continue;
            }
            $entries = scandir($featuresRoot);
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || preg_match('/^[A-Z][A-Za-z0-9]*$/D', $entry) !== 1) {
                    continue;
                }
                $featureDir = $featuresRoot.'/'.$entry;
                if (is_dir($featureDir.'/Config') && is_file($featureDir.'/feature.json')) {
                    $directories[] = $source['path'].'/Features/'.$entry.'/Config';
                }
            }
        }
        $directories = array_values(array_unique($directories));
        sort($directories, SORT_STRING);
        foreach ($directories as $directory) {
            if ($this->project->hasSymlink($directory) || preg_match('~^[A-Za-z0-9_./-]+$~D', $directory) !== 1) {
                throw new RuntimeException('Unsafe Larastan configuration directory: '.$directory);
            }
        }

        return $directories;
    }

    private function larastanAutomaticallyIncluded(): bool
    {
        $file = $this->project->root.'/vendor/phpstan/extension-installer/src/GeneratedConfig.php';
        if (! is_file($file)) {
            return false;
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Cannot read PHPStan extension-installer metadata.');
        }
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($contents) ?? [];
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\ClassConst::class) as $declaration) {
            foreach ($declaration->consts as $constant) {
                if ($constant->name->toString() !== 'EXTENSIONS' || ! $constant->value instanceof Node\Expr\Array_) {
                    continue;
                }
                foreach ($constant->value->items as $item) {
                    if ($item->key instanceof Node\Scalar\String_ && $item->key->value === 'larastan/larastan') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return array<string, string|null> */
    private function plannedFiles(): array
    {
        $errors = $this->project->developmentDependencyErrors();
        if ($errors !== []) {
            throw new RuntimeException(implode(PHP_EOL, $errors));
        }
        $manifest = $this->project->manifestObject();
        $scriptObject = $manifest->scripts ?? new stdClass;
        if (! $scriptObject instanceof stdClass) {
            throw new RuntimeException('Invalid Composer scripts.');
        }
        $scripts = get_object_vars($scriptObject);
        $existing = $scripts['test'] ?? ['pest'];
        $existing = is_array($existing) ? $existing : [$existing];
        $scripts = array_replace($scripts, $this->managedScripts());
        $steps = array_values(array_filter($existing, static fn (mixed $script): bool => ! in_array($script, self::TEST_GATE, true) && ! self::isFullTestRunner($script, $scripts)));
        $scripts['test'] = [...self::TEST_GATE, ...$steps];
        $ci = $scripts['ci'] ?? [];
        $ci = is_array($ci) ? $ci : [$ci];
        $ci = array_values(array_filter($ci, fn (mixed $step): bool => ! in_array($step, [...self::CI_GATE, '@php '.$this->binary().' ci'], true)));
        $scripts['ci'] = [...self::CI_GATE, ...$ci];
        $manifest->scripts = (object) $scripts;
        $files = ['composer.json' => json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", ...$this->managedFiles(), ...new AgentResources($this->project)->plannedFiles()];
        $this->validateDestinations(array_keys($files));

        return $files;
    }

    /** @param list<string> $paths */
    private function validateDestinations(array $paths): void
    {
        foreach ($paths as $path) {
            if ($this->project->hasSymlink($path)) {
                throw new RuntimeException('Refusing to modify symlinked managed file: '.$path);
            }
            for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
                $directory = $this->project->root.'/'.$parent;
                if (file_exists($directory) && ! is_dir($directory)) {
                    throw new RuntimeException('Managed parent is not a directory: '.$parent);
                }
            }
            $file = $this->project->root.'/'.$path;
            if (file_exists($file) && ! is_file($file)) {
                throw new RuntimeException('Managed path is not a regular file: '.$path);
            }
        }
    }

    private function skillDirectory(string $path): ?string
    {
        return str_ends_with($path, '/dune-development/SKILL.md') ? dirname($this->project->root.'/'.$path) : null;
    }

    private function status(string $path, ?string $content): ?string
    {
        $file = $this->project->root.'/'.$path;
        if ($content === null) {
            $directory = $this->skillDirectory($path);

            return is_file($file) || ($directory !== null && is_dir($directory)) ? 'delete' : null;
        }
        if (! is_file($file)) {
            return 'create';
        }

        return file_get_contents($file) === $content ? null : 'update';
    }

    /** @return array<string, string> */
    public function changes(): array
    {
        $changes = [];
        foreach ($this->plannedFiles() as $path => $content) {
            $status = $this->status($path, $content);
            if ($status !== null) {
                $changes[$path] = $status;
            }
        }

        return $changes;
    }

    public function install(): void
    {
        foreach ($this->plannedFiles() as $path => $content) {
            if ($this->status($path, $content) === null) {
                continue;
            }
            if ($content === null) {
                $this->remove($path);
            } else {
                $this->write($path, $content);
            }
        }
    }

    private function remove(string $path): void
    {
        $file = $this->project->root.'/'.$path;
        if (is_file($file) && ! unlink($file)) {
            throw new RuntimeException('Cannot remove stale managed file: '.$path);
        }
        if (preg_match('~/dune-development/references/[^/]+$~D', $path) === 1) {
            $referencesDir = dirname($file);
            if (is_dir($referencesDir) && scandir($referencesDir) === ['.', '..'] && ! rmdir($referencesDir)) {
                throw new RuntimeException('Cannot remove stale managed skill directory: '.$referencesDir);
            }
        }
        $directory = $this->skillDirectory($path);
        if ($directory !== null) {
            $referencesDir = $directory.'/references';
            if (is_dir($referencesDir) && scandir($referencesDir) === ['.', '..'] && ! rmdir($referencesDir)) {
                throw new RuntimeException('Cannot remove stale managed skill directory: '.$referencesDir);
            }
            if (is_dir($directory) && ! rmdir($directory)) {
                throw new RuntimeException('Cannot remove stale managed skill directory: '.$directory);
            }
        }
    }

    /** @return list<string> */
    public function drift(): array
    {
        $errors = $this->project->developmentDependencyErrors();
        $files = [...$this->managedFiles(), ...new AgentResources($this->project)->plannedFiles()];
        $this->validateDestinations(['composer.json', ...array_keys($files)]);
        $scripts = $this->project->manifest()['scripts'] ?? [];
        foreach ($this->managedScripts() as $name => $command) {
            if (! is_array($scripts) || ($scripts[$name] ?? null) !== $command) {
                $errors[] = 'composer.json: managed script '.$name.' changed or missing.';
            }
        }
        $test = is_array($scripts) ? ($scripts['test'] ?? null) : null;
        if (! is_array($test) || array_slice($test, 0, count(self::TEST_GATE)) !== self::TEST_GATE) {
            $errors[] = 'composer.json: test must begin with the process-timeout hook, @dune:check and @dune:tests (full Pest suite).';
        }
        $ci = is_array($scripts) ? ($scripts['ci'] ?? null) : null;
        if (! is_array($ci) || array_slice($ci, 0, count(self::CI_GATE)) !== self::CI_GATE) {
            $errors[] = 'composer.json: ci must begin with the process-timeout hook and @dune:ci.';
        }
        foreach ($files as $path => $content) {
            if ($this->status($path, $content) !== null) {
                $errors[] = $path.': missing or modified managed configuration; run dune sync and review the diff.';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $scripts
     * @param  list<string>  $seen
     */
    private static function isFullTestRunner(mixed $step, array $scripts, array $seen = []): bool
    {
        if (! is_string($step)) {
            return false;
        }
        if (preg_match('~^(?:@php )?(?:(?:vendor/bin/)?pest|artisan test)(?: --(?:parallel|compact|no-tia))*$~D', $step) === 1) {
            return true;
        }
        if (preg_match('~^@([A-Za-z0-9:_-]+)$~D', $step, $match) !== 1 || in_array($match[1], $seen, true)) {
            return false;
        }
        $target = $scripts[$match[1]] ?? null;
        if (is_array($target)) {
            $target = count($target) === 1 ? reset($target) : null;
        }

        return self::isFullTestRunner($target, $scripts, [...$seen, $match[1]]);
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
