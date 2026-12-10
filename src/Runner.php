<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use AIArmada\Dune\Contracts\ProcessExecutor;
use RuntimeException;
use Throwable;

final readonly class Runner
{
    private Project $project;

    private Installer $installer;

    public function __construct(string $root, private ProcessExecutor $executor)
    {
        $this->project = new Project($root);
        $this->installer = new Installer($this->project);
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        if ($args === [] || $args === ['--help'] || $args === ['help'] || $args === ['-h']) {
            return $this->usage(0);
        }
        if (count($args) === 2 && in_array($args[0], ['install', 'sync'], true) && $args[1] === '--dry-run') {
            return $this->output($this->installer->changes());
        }
        if (in_array($args[0], ['scaffold:app', 'scaffold:package', 'scaffold:focused', 'scaffold:sync', 'scaffold:feature'], true)) {
            return $this->scaffold($args);
        }
        if (count($args) === 2 && $args[0] === 'verify:run') {
            return new VerificationHarness($this->project, $this->executor)->run($args[1]);
        }
        if (count($args) === 3 && $args[0] === 'verify:run' && $args[2] === '--dry-run') {
            return $this->output(new VerificationHarness($this->project, $this->executor)->plan($args[1]));
        }
        if (count($args) === 2 && $args[0] === 'tests:discover') {
            return $this->discoverTo($args[1]);
        }
        if (count($args) === 4 && $args[0] === 'tests:shard') {
            return $this->shard($args[1], $args[2], $args[3]);
        }
        if (count($args) >= 3 && $args[0] === 'tests:reconcile') {
            return $this->reconcile($args[1], array_slice($args, 2));
        }
        if (count($args) === 3 && $args[0] === 'routes:compare') {
            $comparison = RouteSnapshot::compare(RouteSnapshot::read($args[1]), RouteSnapshot::read($args[2]));
            $this->output($comparison);

            return $comparison['same'] ? 0 : 1;
        }
        if (in_array(count($args), [2, 3], true) && $args[0] === 'inventory') {
            $resource = new CatalogSet($this->project)->resource($args[1], $args[2] ?? null) ?? throw new RuntimeException('No declared owner for resource: '.$args[1]);

            return $this->output($resource);
        }
        if (count($args) === 2 && $args[0] === 'feature:context') {
            return $this->output(new CatalogSet($this->project)->featureContext($this->project, $args[1]));
        }
        if (in_array($args[0], ['diagnose', 'explain'], true)) {
            return $this->diagnose($args);
        }
        if (count($args) !== 1) {
            return $this->usage(2);
        }

        return match ($args[0]) {
            'install', 'sync' => $this->install(),
            'doctor' => $this->report($this->installer->drift()),
            'verify:map' => $this->report(VerificationMap::check($this->project)),
            'architecture' => $this->report(new Architecture($this->project)->check()),
            'lint' => $this->lint(),
            'format' => $this->tool('pint', ['--config=.dune/pint.json']),
            'analyse' => $this->analyse(),
            'refactor' => $this->tool('rector', ['process', '--config=.dune/rector.php']),
            'check' => $this->check(),
            'tests' => $this->tests(),
            'test', 'ci' => $this->ci(),
            'ci:prepare' => $this->prepareCi(),
            'routes:snapshot' => $this->routesSnapshot(),
            'cache:check' => $this->cacheCheck(),
            'inventory' => $this->output($this->inventory()),
            'rules' => $this->output(Architecture::RULES),
            'coverage' => $this->output(json_decode((string) file_get_contents(dirname(__DIR__).'/resources/rule-coverage.json'), true, 512, JSON_THROW_ON_ERROR)),
            default => throw new RuntimeException('Unknown Dune command: '.$args[0]),
        };
    }

    private function usage(int $code): int
    {
        fwrite($code === 0 ? STDOUT : STDERR, "Usage: dune install|sync [--dry-run]\n       dune doctor|check|lint|format|analyse|refactor|architecture|tests|test|ci|ci:prepare|inventory|rules|coverage|verify:map|routes:snapshot|cache:check\n       dune inventory <table:name|store:name> [domain]\n       dune feature:context <repository-relative-feature-path-or-file>\n       dune diagnose [--json] [--architecture-only] [--rule=<id>] [--feature=<name>]\n       dune explain <diagnostic-id> [--architecture-only]\n       dune routes:compare <before> <after>\n       dune scaffold:app [--apply]\n       dune scaffold:package <source-root> [--apply]\n       dune scaffold:focused <source-root> <Name> [--apply]\n       dune scaffold:sync <source-root> [--apply]\n       dune scaffold:feature <source-root> <Name> [--apply]\n       dune verify:run <journey> [--dry-run]\n       dune tests:discover <new-directory>\n       dune tests:shard <discovery-directory> <index/total> <new-directory>\n       dune tests:reconcile <discovery-directory> <shard-directory>...\n");

        return $code;
    }

    private function install(): int
    {
        $this->installer->install();
        fwrite(STDOUT, "Dune configured. Review and commit the managed files.\n");

        return 0;
    }

    private function prepareCi(): int
    {
        $scripts = $this->project->manifest()['scripts'] ?? [];
        if (! is_array($scripts)) {
            throw new RuntimeException('Invalid Composer scripts.');
        }
        if (! array_key_exists('dune:prepare', $scripts)) {
            return 0;
        }

        return $this->process($this->composerCommand(['run-script', 'dune:prepare']), $this->composerEnvironment());
    }

    private function ci(): int
    {
        $drift = $this->installer->drift();

        if ($drift !== []) {
            return $this->report($drift);
        }
        $result = $this->process($this->composerCommand(['test']), $this->composerEnvironment());
        if ($result === 0 && $this->project->applicationDirectory() !== null) {
            return $this->cacheCheck();
        }

        return $result;
    }

    private function check(): int
    {
        $drift = $this->installer->drift();
        if ($drift !== []) {
            return $this->report($drift);
        }

        $results = [$this->report(new Architecture($this->project)->check()), $this->lint(), $this->analyse()];

        if (file_exists($this->project->root.'/verify/feature-map') || $this->project->hasSymlink('verify/feature-map')) {
            $results[] = $this->report(VerificationMap::check($this->project));
        }

        return max($results);
    }

    private function lint(): int
    {
        return max($this->tool('pint', ['--test', '-v', '--config=.dune/pint.json']), $this->tool('rector', ['process', '--dry-run', '--config=.dune/rector.php']));
    }

    private function analyse(): int
    {
        return $this->tool('phpstan', $this->analysisArguments());
    }

    /** @return list<string> */
    private function analysisArguments(): array
    {
        $paths = [];
        foreach ($this->project->qualityPaths() as $path) {
            if (preg_match('~(^|/)tests$~D', $path)) {
                continue;
            }
            if (preg_match('~(^|/)bootstrap$~D', $path)) {
                array_push($paths, ...$this->project->phpFiles($path));

                continue;
            }
            $paths[] = $path;
        }

        return ['analyse', '--configuration=.dune/phpstan.neon', '--no-progress', ...$paths];
    }

    /** @param list<string> $args */
    private function diagnose(array $args): int
    {
        $explain = array_shift($args) === 'explain';
        $id = $explain ? array_shift($args) : null;
        if ($explain && ($id === null || preg_match('/^DUNE-[a-f0-9]{64}$/D', $id) !== 1)) {
            return $this->usage(2);
        }
        $rule = null;
        $feature = null;
        $architectureOnly = false;
        $json = false;
        foreach ($args as $arg) {
            if ($arg === '--json' && ! $json && ! $explain) {
                $json = true;
            } elseif ($arg === '--architecture-only' && ! $architectureOnly) {
                $architectureOnly = true;
            } elseif (! $explain && $rule === null && str_starts_with($arg, '--rule=') && strlen($arg) > 7) {
                $rule = substr($arg, 7);
            } elseif (! $explain && $feature === null && str_starts_with($arg, '--feature=') && strlen($arg) > 10) {
                $feature = substr($arg, 10);
            } else {
                return $this->usage(2);
            }
        }

        $checks = [];
        $findings = [];
        $blockers = [];
        $catalog = null;
        try {
            $catalog = new CatalogSet($this->project);
            $checks[] = 'catalog';
        } catch (Throwable $exception) {
            $blockers[] = ['check' => 'catalog', 'message' => $exception->getMessage()];
        }
        $diagnostics = new Diagnostics($this->project, $catalog);
        if ($catalog !== null) {
            try {
                array_push($findings, ...$diagnostics->architecture(new Architecture($this->project)->check()));
                $checks[] = 'architecture';
            } catch (Throwable $exception) {
                $blockers[] = ['check' => 'architecture', 'message' => $exception->getMessage()];
            }
        } else {
            $blockers[] = ['check' => 'architecture', 'message' => 'A valid catalog is required for architecture analysis.'];
        }
        if (file_exists($this->project->root.'/verify/feature-map') || $this->project->hasSymlink('verify/feature-map')) {
            try {
                array_push($findings, ...$diagnostics->architecture(VerificationMap::check($this->project)));
                $checks[] = 'feature-map';
            } catch (Throwable $exception) {
                $blockers[] = ['check' => 'feature-map', 'message' => $exception->getMessage()];
            }
        }
        if (! $architectureOnly) {
            $trustedConfiguration = false;
            try {
                $drift = $this->installer->drift();
                foreach ($drift as $error) {
                    $blockers[] = ['check' => 'doctor', 'message' => $error];
                }
                if ($drift === []) {
                    $trustedConfiguration = true;
                    $checks[] = 'doctor';
                }
            } catch (Throwable $exception) {
                $blockers[] = ['check' => 'doctor', 'message' => $exception->getMessage()];
            }
            if ($catalog === null) {
                $blockers[] = ['check' => 'phpstan', 'message' => 'A valid catalog is required for ownership analysis.'];
            } elseif (! $trustedConfiguration) {
                $blockers[] = ['check' => 'phpstan', 'message' => 'Resolve managed configuration drift before relying on PHPStan results.'];
            } else {
                try {
                    $binary = $this->project->root.'/vendor/bin/phpstan';
                    if (! is_file($binary)) {
                        throw new RuntimeException('Missing tool: phpstan. Run composer install.');
                    }
                    $exit = 0;
                    $failure = null;
                    try {
                        $output = $this->executor->capture([PHP_BINARY, $binary, ...$this->analysisArguments(), '--error-format=json'], $this->project->root, []);
                    } catch (ProcessFailure $exception) {
                        $failure = $exception;
                        $output = $exception->output;
                        $exit = $exception->exitStatus;
                    }
                    try {
                        $analysis = $diagnostics->phpstan($output, $exit);
                    } catch (Throwable $exception) {
                        if ($failure !== null) {
                            throw new RuntimeException($failure->diagnosticDetail().' (invalid PHPStan report: '.$exception->getMessage().')', 0, $exception);
                        }

                        throw $exception;
                    }
                    array_push($findings, ...$analysis['findings']);
                    foreach ($analysis['blockers'] as $blocker) {
                        $blockers[] = ['check' => 'phpstan', 'message' => $blocker];
                    }
                    if ($analysis['blockers'] === []) {
                        $checks[] = 'phpstan';
                        if ($failure !== null && $failure->errorOutput !== '') {
                            fwrite(STDERR, $failure->errorOutput);
                        }
                    } elseif ($failure !== null) {
                        $blockers[] = ['check' => 'phpstan', 'message' => $failure->diagnosticDetail()];
                    }
                } catch (Throwable $exception) {
                    $blockers[] = ['check' => 'phpstan', 'message' => $exception->getMessage()];
                }
            }
        }
        $report = $diagnostics->report($findings, $blockers, $checks, $rule, $feature, $id);
        $report['scope'] = $architectureOnly ? 'architecture-only' : 'architecture-and-phpstan';
        if ($explain && $report['selected_findings'] === 0) {
            $report['explanation'] = 'No current finding matches this diagnostic ID. Run diagnose again; IDs identify the current location and message.';
        }
        $this->output($report);

        return $blockers !== [] || ($explain && $report['selected_findings'] === 0) ? 2 : ($findings === [] ? 0 : 1);
    }

    private function tests(): int
    {
        $arguments = $this->testArguments();
        $binary = $this->project->root.'/vendor/bin/pest';
        if (! is_file($binary)) {
            throw new RuntimeException('Missing tool: pest. Run composer install.');
        }
        $inventory = new TestInventory($this->project);
        $selection = $inventory->configurationErrors();
        if ($selection !== []) {
            return $this->report($selection);
        }
        $prefix = sys_get_temp_dir().'/dune-tests-'.bin2hex(random_bytes(16));
        $xml = $prefix.'.xml';
        $map = $prefix.'.json';
        $junit = $prefix.'.junit.xml';
        try {
            $metadata = $this->captureDiscovery($binary, $xml, $map);
            $discovery = $this->readEvidence($xml);
            $missing = $inventory->missing($discovery, $metadata['files'], $metadata['root']);
            if ($missing !== []) {
                return $this->report(array_map(static fn (string $file): string => $file.': [test-discovery] Test file omitted by Pest. Include it in the root test suite.', $missing));
            }

            $result = $this->tool('pest', [...$arguments, '--log-junit', $junit]);
            if ($result !== 0) {
                return $result;
            }
            if (! is_file($junit)) {
                throw new RuntimeException('Pest did not produce the required execution report.');
            }

            return $this->report($inventory->executionErrors($discovery, (string) file_get_contents($junit), $metadata['identities'], $metadata['root'], $metadata['pestRoot'], $metadata['files']));
        } finally {
            foreach ([$xml, $map, $junit] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /** @param list<string> $args */
    private function scaffold(array $args): int
    {
        $apply = end($args) === '--apply';
        if ($apply) {
            array_pop($args);
        }
        $scaffolder = new Scaffolder($this->project);
        $application = $this->project->applicationDirectory();
        $files = match ($args[0]) {
            'scaffold:app' => count($args) === 1 && $application !== null ? $scaffolder->platform(ltrim($application.'/app', '/'), true) : throw new RuntimeException('Use scaffold:app in a Laravel application.'),
            'scaffold:package' => count($args) === 2 ? $scaffolder->platform($args[1], false) : throw new RuntimeException('Supply a production package source root.'),
            'scaffold:focused' => count($args) === 3 ? $scaffolder->focusedPackage($args[1], $args[2]) : throw new RuntimeException('Supply a package source root and provider name.'),
            'scaffold:sync' => count($args) === 2 ? $scaffolder->platform($args[1]) : throw new RuntimeException('Supply the production source root to synchronize.'),
            'scaffold:feature' => count($args) === 3 ? $scaffolder->feature($args[1], $args[2]) : throw new RuntimeException('Supply a source root and feature name.'),
            default => throw new RuntimeException('Unknown scaffold command.'),
        };

        return $this->output($scaffolder->plan($files, $apply, $args[0] === 'scaffold:sync'));
    }

    /** @return array{root: ?string, pestRoot: ?string, files: array<string, mixed>, identities: array<string, mixed>} */
    private function captureDiscovery(string $binary, string $xml, string $map): array
    {
        $this->executor->capture([PHP_BINARY, '-d', 'auto_prepend_file='.dirname(__DIR__).'/bin/test-discovery.php', $binary, '--no-tia', '--list-tests-xml', $xml, '--colors=never'], $this->project->root, ['DUNE_TEST_DISCOVERY_MAP' => $map]);
        $this->readEvidence($xml);

        return $this->discoveryMetadata($map);
    }

    /** @return array{root: ?string, pestRoot: ?string, files: array<string, mixed>, identities: array<string, mixed>} */
    private function discoveryMetadata(string $map): array
    {
        $metadata = JsonDocument::decode($this->readEvidence($map), 'Pest test discovery metadata');
        $root = $metadata['root'] ?? null;
        $pestRoot = $metadata['pestRoot'] ?? null;
        if (($root !== null && ! is_string($root)) || ($pestRoot !== null && ! is_string($pestRoot)) || ! is_array($metadata['files'] ?? null) || ! is_array($metadata['identities'] ?? null)) {
            throw new RuntimeException('Invalid Pest discovery metadata.');
        }

        return ['root' => $root, 'pestRoot' => $pestRoot, 'files' => $metadata['files'], 'identities' => $metadata['identities']];
    }

    private static function pestRootPath(string $checkoutRoot): ?string
    {
        $autoload = realpath($checkoutRoot.'/vendor/autoload.php');
        if ($autoload === false) {
            return null;
        }
        $vendorPath = dirname($autoload);
        $rootPath = dirname($vendorPath);
        $installedFile = $vendorPath.'/composer/installed.php';
        if (is_file($installedFile)) {
            $installed = require $installedFile;
            $root = is_array($installed) ? ($installed['root'] ?? null) : null;
            $installPath = is_array($root) ? ($root['install_path'] ?? null) : null;
            if (is_string($installPath)) {
                $rootPath = realpath($installPath) ?: $rootPath;
            }
        }

        return rtrim(str_replace('\\', '/', $rootPath), '/');
    }

    private function readEvidence(string $path): string
    {
        if (is_link($path) || ! is_file($path)) {
            throw new RuntimeException('Missing or symlinked test evidence: '.$path);
        }
        $content = file_get_contents($path);
        if ($content === false || $content === '') {
            throw new RuntimeException('Cannot read test evidence: '.$path);
        }

        return $content;
    }

    /** @return list<string> */
    private function testArguments(): array
    {
        $workers = getenv('DUNE_TEST_PROCESSES');
        if ($workers !== false && $workers !== 'auto' && (! preg_match('/^[1-9][0-9]*$/D', $workers) || filter_var($workers, FILTER_VALIDATE_INT) === false)) {
            throw new RuntimeException('DUNE_TEST_PROCESSES must be an integer greater than zero or auto.');
        }
        $arguments = ['--no-tia', '--fail-on-skipped', '--fail-on-incomplete', '--fail-on-risky', '--fail-on-empty-test-suite'];
        if ($workers === 'auto') {
            $arguments[] = '--parallel';
        } elseif ($workers !== false && (int) $workers > 1) {
            array_push($arguments, '--parallel', '--processes='.$workers);
        }

        return $arguments;
    }

    private function evidenceDirectory(string $directory): string
    {
        if (file_exists($directory) || is_link($directory) || ! mkdir($directory, 0700)) {
            throw new RuntimeException('Use a new evidence output directory.');
        }

        return realpath($directory) ?: throw new RuntimeException('Cannot resolve evidence output.');
    }

    private function discoverTo(string $directory): int
    {
        $binary = $this->project->root.'/vendor/bin/pest';
        if (! is_file($binary)) {
            throw new RuntimeException('Missing tool: pest. Run composer install.');
        }
        $inventory = new TestInventory($this->project);
        $errors = $inventory->configurationErrors();
        if ($errors !== []) {
            return $this->report($errors);
        }
        $directory = $this->evidenceDirectory($directory);
        $xml = $directory.'/discovery.xml';
        $metadata = $this->captureDiscovery($binary, $xml, $directory.'/metadata.json');
        $discovery = $this->readEvidence($xml);
        $missing = array_map(static fn (string $file): string => $file.': [test-discovery] Test file omitted by Pest.', $inventory->missing($discovery, $metadata['files'], $metadata['root']));
        $identityErrors = $inventory->discoveryErrors($discovery, $metadata['identities']);

        return $this->report([...$missing, ...$identityErrors]);
    }

    private function discoveryDigest(string $directory): string
    {
        return hash('sha256', $this->readEvidence($directory.'/discovery.xml')."\0".$this->readEvidence($directory.'/metadata.json'));
    }

    private function shard(string $discoveryDirectory, string $selection, string $outputDirectory): int
    {
        if (preg_match('~^([1-9][0-9]{0,5})/([1-9][0-9]{0,5})$~D', $selection, $parts) !== 1 || (int) $parts[1] > (int) $parts[2]) {
            throw new RuntimeException('Invalid shard selection; use index/total.');
        }
        $binary = $this->project->root.'/vendor/bin/pest';
        if (! is_file($binary)) {
            throw new RuntimeException('Missing tool: pest. Run composer install.');
        }
        $inventory = new TestInventory($this->project);
        $errors = $inventory->configurationErrors();
        if ($errors !== []) {
            return $this->report($errors);
        }
        $discovery = $this->readEvidence($discoveryDirectory.'/discovery.xml');
        $metadata = $this->discoveryMetadata($discoveryDirectory.'/metadata.json');
        $missing = array_map(static fn (string $file): string => $file.': [test-discovery] Test file omitted by Pest.', $inventory->missing($discovery, $metadata['files'], $metadata['root']));
        $identityErrors = $inventory->discoveryErrors($discovery, $metadata['identities']);
        if ($missing !== [] || $identityErrors !== []) {
            return $this->report([...$missing, ...$identityErrors]);
        }
        $digest = $this->discoveryDigest($discoveryDirectory);
        $arguments = $this->testArguments();
        $directory = $this->evidenceDirectory($outputDirectory);
        $junit = $directory.'/junit.xml';
        $status = $this->tool('pest', [...$arguments, '--shard='.$selection, '--log-junit', $junit]);
        $receipt = [
            'schema' => 1,
            'root' => $this->project->root,
            'pestRoot' => self::pestRootPath($this->project->root),
            'index' => (int) $parts[1],
            'total' => (int) $parts[2],
            'status' => $status,
            'discovery' => $digest,
            'junit' => is_file($junit) && ! is_link($junit) && filesize($junit) > 0 ? hash('sha256', $this->readEvidence($junit)) : null,
        ];
        if (file_put_contents($directory.'/receipt.json', json_encode($receipt, JSON_THROW_ON_ERROR)."\n", LOCK_EX) === false) {
            throw new RuntimeException('Cannot write shard receipt.');
        }
        if ($status === 0 && $receipt['junit'] === null) {
            throw new RuntimeException('Pest did not produce the required shard execution report.');
        }

        return $status;
    }

    /** @param list<string> $reports */
    private function reconcile(string $directory, array $reports): int
    {
        $inventory = new TestInventory($this->project);
        $metadata = $this->discoveryMetadata($directory.'/metadata.json');
        $discovery = $this->readEvidence($directory.'/discovery.xml');
        $errors = $inventory->configurationErrors();
        $digest = $this->discoveryDigest($directory);
        $executions = [];
        $executionRoots = [];
        $executionPestRoots = [];
        $total = null;
        foreach ($reports as $report) {
            $receipt = JsonDocument::decode($this->readEvidence($report.'/receipt.json'), 'shard receipt');
            $index = $receipt['index'] ?? null;
            $count = $receipt['total'] ?? null;
            $shardRoot = $receipt['root'] ?? null;
            $shardPestRoot = $receipt['pestRoot'] ?? null;
            if (($receipt['schema'] ?? null) !== 1 || ! is_int($index) || ! is_int($count) || $index < 1 || $count < $index || $count > 999999 || ($total !== null && $count !== $total) || isset($executions[$index]) || ($receipt['discovery'] ?? null) !== $digest || ($shardRoot !== null && ! is_string($shardRoot)) || ($shardPestRoot !== null && ! is_string($shardPestRoot))) {
                throw new RuntimeException('Invalid, duplicate or mismatched shard receipt: '.$report);
            }
            if (($receipt['status'] ?? null) !== 0) {
                throw new RuntimeException('Failed shard execution: '.$report);
            }
            $content = $this->readEvidence($report.'/junit.xml');
            if (($receipt['junit'] ?? null) !== hash('sha256', $content)) {
                throw new RuntimeException('Shard execution report digest mismatch: '.$report);
            }
            $total = $count;
            $executions[$index] = $content;
            $executionRoots[$index] = $shardRoot;
            $executionPestRoots[$index] = $shardPestRoot;
        }
        if ($total === null || count($executions) !== $total) {
            $errors[] = '[test-execution] Incomplete shard receipt set.';
        }
        ksort($executions);
        ksort($executionRoots);
        ksort($executionPestRoots);

        return $this->report([...$errors, ...array_map(static fn (string $file): string => $file.': [test-discovery] Test file omitted by Pest.', $inventory->missing($discovery, $metadata['files'], $metadata['root'])), ...$inventory->distributedExecutionErrors($discovery, array_values($executions), $metadata['identities'], $metadata['root'], array_values($executionRoots), $metadata['pestRoot'], array_values($executionPestRoots), $metadata['files'])]);
    }

    /** @param list<string> $args */
    private function tool(string $name, array $args): int
    {
        $binary = $this->project->root.'/vendor/bin/'.$name;
        if (! is_file($binary)) {
            throw new RuntimeException('Missing tool: '.$name.'. Run composer install.');
        }

        return $this->process([PHP_BINARY, $binary, ...$args]);
    }

    /** @return list<array<string, mixed>> */
    private function inventory(): array
    {
        $result = [];
        $catalogs = new CatalogSet($this->project);
        foreach ($catalogs->catalogs as $catalog) {
            $owners = $catalog->owners;
            $writers = $catalog->writers;
            ksort($owners, SORT_STRING);
            ksort($writers, SORT_STRING);
            foreach ($writers as &$resources) {
                sort($resources, SORT_STRING);
            }
            unset($resources);
            $exports = array_keys($catalog->exports);
            sort($exports, SORT_STRING);
            $member = Project::memberForPath($catalog->source['path'], $catalogs->members);
            $result[] = [...$catalog->source, 'member' => $member, 'package' => $catalogs->coordinates[$member]['package'], 'member_application' => $catalogs->coordinates[$member]['application'], 'declared_local_dependencies' => $catalogs->declaredDependencies[$member], 'domains' => $catalogs->domainsForPath($catalog->source['path']), 'modular' => $catalog->modular(), 'features' => $catalog->features, 'exports' => $exports, 'owners' => $owners, 'writers' => $writers];
        }
        usort($result, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));

        return $result;
    }

    private function cacheCheck(): int
    {
        $root = $this->project->applicationPath() ?? throw new RuntimeException('This verification command requires a Laravel application.');
        $platform = is_file($root.'/app/Platform/FeatureCatalog.php');
        $tempDir = sys_get_temp_dir().'/dune-cache-'.bin2hex(random_bytes(16));
        if (! mkdir($tempDir, 0700)) {
            throw new RuntimeException('Cannot create temporary cache verification directory.');
        }
        $tempDir = realpath($tempDir) ?: $tempDir;
        $environment = [
            'APP_ROUTES_CACHE' => $tempDir.'/routes.php',
            'APP_CONFIG_CACHE' => $tempDir.'/config.php',
            'APP_PLATFORM_CACHE' => $tempDir.'/platform.php',
            'APP_SERVICES_CACHE' => $tempDir.'/services.php',
            'APP_PACKAGES_CACHE' => $tempDir.'/packages.php',
        ];
        $originsPath = $tempDir.'/route-origins.json';
        $beforeEnvironment = [
            ...$environment,
            'APP_SERVICES_CACHE' => $tempDir.'/before-services.php',
            'DUNE_ROUTE_ORIGINS_FILE' => $originsPath,
        ];
        $result = 0;
        $platformAttempted = false;
        $primary = null;
        try {
            $routeCommand = $this->routeSnapshotCommand($root);
            $beforeRaw = $this->captureRawRoutes($beforeEnvironment, $routeCommand);
            $before = RouteSnapshot::decode($beforeRaw);
            $routeOrigins = in_array('-d', $routeCommand, true) ? RouteSnapshot::readOrigins($originsPath, $before) : [];
            if ($platform) {
                $catalogClass = 'App\\'.'Platform\\FeatureCatalog';
                $autoload = is_file($root.'/vendor/autoload.php') ? $root.'/vendor/autoload.php' : $this->project->root.'/vendor/autoload.php';
                $resolved = trim($this->executor->capture(
                    [PHP_BINARY, '-r', 'require '.var_export($autoload, true).'; echo method_exists('.var_export($catalogClass, true).', "cachePath") ? '.$catalogClass.'::cachePath('.var_export($root, true).') : "";'],
                    $root,
                    $environment,
                ));
                if ($resolved !== $environment['APP_PLATFORM_CACHE']) {
                    throw new RuntimeException('Platform FeatureCatalog does not support APP_PLATFORM_CACHE isolation; run dune scaffold:sync.');
                }
                $platformAttempted = true;
                $result = $this->artisan(['platform:cache'], $environment);
                if ($result === 0 && ! is_file($environment['APP_PLATFORM_CACHE'])) {
                    throw new RuntimeException('Platform cache verification did not write the isolated platform cache.');
                }
            }
            if ($result === 0) {
                $result = $this->artisan(['config:cache'], $environment);
                if ($result === 0 && ! is_file($environment['APP_CONFIG_CACHE'])) {
                    throw new RuntimeException('Config cache verification did not write the isolated config cache.');
                }
            }
            $routesCached = false;
            if ($result === 0 && $before !== []) {
                $result = $this->artisan(['route:cache'], $environment);
                if ($result === 0 && ! is_file($environment['APP_ROUTES_CACHE'])) {
                    throw new RuntimeException('Route cache verification did not write the isolated route cache.');
                }
                $routesCached = $result === 0;
            }
            if ($result === 0) {
                $afterRaw = $this->captureRawRoutes($environment, $routeCommand);
                $comparison = RouteSnapshot::compare($before, RouteSnapshot::decode($afterRaw));
                [$featureNamespaces, $featurePaths] = $this->projectRoutePrefixes();
                $emptyFeatureMiddleware = array_values(array_unique([
                    ...RouteSnapshot::emptyFeatureMiddlewareRoutes($beforeRaw, $featureNamespaces, $featurePaths, $routeOrigins),
                    ...RouteSnapshot::emptyFeatureMiddlewareRoutes($afterRaw, $featureNamespaces, $featurePaths, $routeOrigins),
                ]));
                $payload = [...$comparison, 'routesCached' => $routesCached];
                if ($emptyFeatureMiddleware !== []) {
                    $payload['emptyFeatureMiddleware'] = $emptyFeatureMiddleware;
                }
                $this->output($payload);
                $result = $comparison['same'] && $emptyFeatureMiddleware === [] ? 0 : 1;
            }
        } catch (Throwable $error) {
            $primary = $error;

            throw $error;
        } finally {
            try {
                if ($platformAttempted) {
                    try {
                        $result = max($result, $this->artisan(['platform:clear'], $environment));
                    } catch (Throwable $cleanupError) {
                        if ($primary === null) {
                            throw $cleanupError;
                        }
                    }
                }
            } finally {
                if (is_dir($tempDir)) {
                    $entries = scandir($tempDir);
                    if ($entries === false) {
                        $result = max($result, 1);
                    } else {
                        foreach ($entries as $entry) {
                            if ($entry === '.' || $entry === '..') {
                                continue;
                            }
                            $file = $tempDir.'/'.$entry;
                            if ((is_file($file) || is_link($file)) && ! unlink($file)) {
                                $result = max($result, 1);
                            }
                        }
                    }
                    if (! rmdir($tempDir)) {
                        $result = max($result, 1);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private function composerCommand(array $arguments): array
    {
        $binary = $_SERVER['COMPOSER_BINARY'] ?? getenv('COMPOSER_BINARY');
        if (! is_string($binary) || $binary === '') {
            return ['composer', ...$arguments];
        }
        $header = is_file($binary) ? file_get_contents($binary, false, null, 0, 32) : false;
        if (is_string($header) && str_starts_with($header, '<?php')) {
            return [PHP_BINARY, $binary, ...$arguments];
        }

        return is_executable($binary) ? [$binary, ...$arguments] : [PHP_BINARY, $binary, ...$arguments];
    }

    /** @return array<string, string|false> */
    private function composerEnvironment(): array
    {
        return [
            'COMPOSER' => $this->project->root.'/composer.json',
            'COMPOSER_SKIP_SCRIPTS' => false,
        ];
    }

    private function routesSnapshot(): int
    {
        $root = $this->project->applicationPath() ?? throw new RuntimeException('This verification command requires a Laravel application.');
        $environment = ['APP_ROUTES_CACHE' => sys_get_temp_dir().'/dune-routes-'.bin2hex(random_bytes(16)).'.php'];
        $autoload = $this->routeSnapshotAutoload($root);
        if ($autoload !== null) {
            $environment['DUNE_ROUTE_SNAPSHOT_AUTOLOAD'] = $autoload;
        }

        return $this->executor->execute(
            $this->routeSnapshotCommand($root),
            $root,
            $environment,
        );
    }

    /**
     * @param  array<string, string|false>  $environment
     * @param  list<string>  $command
     */
    private function captureRawRoutes(array $environment, array $command): string
    {
        $root = $this->project->applicationPath() ?? throw new RuntimeException('This verification command requires a Laravel application.');
        $autoload = $this->routeSnapshotAutoload($root);
        if ($autoload !== null) {
            $environment['DUNE_ROUTE_SNAPSHOT_AUTOLOAD'] = $autoload;
        }

        return $this->executor->capture($command, $root, $environment);
    }

    private function routeSnapshotAutoload(string $root): ?string
    {
        foreach ([$root.'/vendor/autoload.php', $this->project->root.'/vendor/autoload.php'] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function routeSnapshotCommand(string $root): array
    {
        if (is_file($root.'/bootstrap/app.php') && $this->routeSnapshotAutoload($root) !== null) {
            return [PHP_BINARY, '-d', 'auto_prepend_file='.dirname(__DIR__).'/bin/route-snapshot.php', 'artisan', 'route:list', '--json', '-vv'];
        }

        return [PHP_BINARY, 'artisan', 'route:list', '--json', '-vv'];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function projectRoutePrefixes(): array
    {
        $namespaces = [];
        $paths = [];
        $appDir = $this->project->applicationDirectory();
        foreach ($this->project->sources() as $source) {
            $namespaces[] = rtrim($source['namespace'], '\\').'\\';
        }
        $trimmedRoot = ltrim($this->project->root, '/');
        foreach ($this->project->paths() as $path) {
            if (preg_match('~(^|/)tests$~D', $path) === 1) {
                continue;
            }
            $trimmed = rtrim($path, '/');
            $paths[] = $trimmed.'/';
            if ($appDir !== null && $appDir !== '' && str_starts_with($trimmed, $appDir.'/')) {
                $paths[] = substr($trimmed, strlen($appDir) + 1).'/';
            }
            $paths[] = $this->project->root.'/'.$trimmed.'/';
            if ($trimmedRoot !== '') {
                $paths[] = $trimmedRoot.'/'.$trimmed.'/';
            }
        }

        return [array_values(array_unique($namespaces)), array_values(array_unique($paths))];
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string|false>  $environment
     */
    private function artisan(array $args, array $environment): int
    {
        $root = $this->project->applicationPath() ?? throw new RuntimeException('This verification command requires a Laravel application.');

        return $this->executor->execute([PHP_BINARY, 'artisan', ...$args], $root, $environment);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    private function process(array $command, array $environment = []): int
    {
        return $this->executor->execute($command, $this->project->root, $environment);
    }

    /** @param list<string> $errors */
    private function report(array $errors): int
    {
        foreach ($errors as $error) {
            fwrite(STDERR, $error.PHP_EOL);
        }

        return $errors === [] ? 0 : 1;
    }

    private function output(mixed $value): int
    {
        fwrite(STDOUT, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);

        return 0;
    }
}
