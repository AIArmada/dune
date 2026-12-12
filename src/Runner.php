<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use AIArmada\Dune\Contracts\ProcessExecutor;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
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
        if (in_array($args[0], ['scaffold:focused', 'scaffold:feature'], true)) {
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
        if (count($args) === 2 && in_array($args[0], ['routes:snapshot', 'cache:check'], true)) {
            $root = $this->project->applicationPath($args[1]);

            return $args[0] === 'routes:snapshot' ? $this->routesSnapshot($root) : $this->cacheCheck($root);
        }
        if (count($args) !== 1) {
            return $this->usage(2);
        }

        return match ($args[0]) {
            'install', 'sync' => $this->install(),
            'doctor' => $this->report($this->installer->drift()),
            'verify:map' => $this->report(VerificationMap::check($this->project)),
            'architecture' => $this->architecture(),
            'analyse' => $this->analyse(),
            'check' => $this->check(),
            'tests' => $this->tests(),
            'ci' => $this->ci(),
            'routes:snapshot' => $this->routesSnapshot($this->project->applicationPath()),
            'cache:check' => $this->cacheCheck($this->project->applicationPath()),
            'inventory' => $this->output($this->inventory()),
            'rules' => $this->output(Architecture::RULES),
            'coverage' => $this->output(json_decode((string) file_get_contents(dirname(__DIR__).'/resources/rule-coverage.json'), true, 512, JSON_THROW_ON_ERROR)),
            default => throw new RuntimeException('Unknown Dune command: '.$args[0]),
        };
    }

    private function usage(int $code): int
    {
        fwrite($code === 0 ? STDOUT : STDERR, "Usage: dune install|sync [--dry-run]\n       dune doctor|check|analyse|architecture|tests|ci|inventory|rules|coverage|verify:map\n       dune routes:snapshot|cache:check [workspace-member]\n       dune inventory <table:name|store:name> [domain]\n       dune feature:context <repository-relative-feature-path-or-file>\n       dune diagnose [--json] [--architecture-only] [--rule=<id>] [--feature=<name>]\n       dune explain <diagnostic-id> [--architecture-only]\n       dune routes:compare <before> <after>\n       dune scaffold:focused <source-root> <Name> [--apply]\n       dune scaffold:feature <source-root> <Name> [--apply]\n       dune verify:run <journey> [--dry-run]\n       dune tests:discover <new-directory>\n       dune tests:shard <discovery-directory> <index/total> <new-directory>\n       dune tests:reconcile <discovery-directory> <shard-directory>...\n");

        return $code;
    }

    private function install(): int
    {
        $this->installer->install();
        fwrite(STDOUT, "Dune configured. Review and commit the managed files.\n");

        return 0;
    }

    private function ci(): int
    {
        $result = $this->check();
        if ($result === 0) {
            $result = $this->tests();
        }
        if ($result === 0) {
            foreach ($this->project->applicationDirectories() as $member) {
                $result = max($result, $this->cacheCheck($this->project->applicationPath($member)));
            }
        }

        return $result;
    }

    private function check(): int
    {
        $drift = $this->installer->drift();
        if ($drift !== []) {
            return $this->report($drift);
        }

        $results = [$this->architecture(), $this->analyse()];

        if (file_exists($this->project->root.'/verify/feature-map') || $this->project->hasSymlink('verify/feature-map')) {
            $results[] = $this->report(VerificationMap::check($this->project));
        }

        return max($results);
    }

    private function architecture(): int
    {
        $errors = [];
        $diagnostics = new Diagnostics($this->project, new CatalogSet($this->project));
        foreach ($diagnostics->unique($diagnostics->architecture(new Architecture($this->project)->check())) as $finding) {
            $line = $finding['file'].($finding['line'] === null ? '' : ':'.$finding['line']).' ['.$finding['rule'].'] '.$finding['message'];
            if ($finding['classification'] === 'unknown') {
                fwrite(STDOUT, $line.PHP_EOL);
            } else {
                $errors[] = $line;
            }
        }

        return $this->report($errors);
    }

    private function analyse(): int
    {
        $diagnostics = new Diagnostics($this->project, new CatalogSet($this->project));
        $analysis = $this->captureAnalysis($diagnostics);
        $errors = [];
        foreach ($analysis['findings'] as $finding) {
            $line = $finding['file'].':'.($finding['line'] ?? 0).' ['.$finding['rule'].'] '.$finding['message'].(isset($finding['analysis_file']) ? ' (analysed in '.$finding['analysis_file'].')' : '').(isset($finding['context']) ? ' (context: '.$finding['context'].')' : '');
            if ($finding['classification'] === 'unknown') {
                fwrite(STDOUT, $line.PHP_EOL);
            } else {
                $errors[] = $line;
            }
        }
        if ($analysis['blockers'] !== []) {
            $this->report([...$errors, ...$analysis['blockers']]);

            return 2;
        }

        return $this->report($errors);
    }

    /** @return list<string> */
    private function analysisPaths(): array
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

        return array_values(array_unique($paths));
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
                    $analysis = $this->captureAnalysis($diagnostics);
                    array_push($findings, ...$analysis['findings']);
                    foreach ($analysis['blockers'] as $blocker) {
                        $blockers[] = ['check' => 'phpstan', 'message' => $blocker];
                    }
                    if ($analysis['blockers'] === []) {
                        $checks[] = 'phpstan';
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

        return $blockers !== [] || ($explain && $report['selected_findings'] === 0) ? 2 : ($report['violations'] === 0 ? 0 : 1);
    }

    /** @return array{findings: list<array<string, mixed>>, blockers: list<string>} */
    private function captureAnalysis(Diagnostics $diagnostics): array
    {
        $sources = $this->project->sources();
        $coordinates = $this->project->memberCoordinates($this->project->memberDirectories());
        $contexts = new WorkspaceContexts($this->project, $sources, $coordinates);
        $plan = $contexts->analysisPlan($this->project, $this->analysisPaths());
        $findings = [];
        $blockers = [];
        foreach ($plan['missing'] as $path) {
            $blockers[] = 'No observed Composer autoload context for '.$path.'. Install the member dependencies or compose the local source in an owning host.';
        }
        $vendor = ComposerInstallation::vendorDirectory($this->project->manifest());
        $binary = $vendor === null ? null : $this->project->root.'/'.$vendor.'/phpstan/phpstan/phpstan.phar';
        if ($binary === null || ! is_file($binary)) {
            return ['findings' => [], 'blockers' => [...$blockers, 'Missing tool: PHPStan PHAR in the root Composer installation. Run composer install.']];
        }
        foreach ($plan['contexts'] as $member => $context) {
            try {
                $analysis = $this->captureContextAnalysis($diagnostics, $binary, $member, $context);
                array_push($findings, ...$analysis['findings']);
                array_push($blockers, ...$analysis['blockers']);
            } catch (Throwable $exception) {
                $blockers[] = 'Composer context '.$member.': '.$exception->getMessage();
            }
        }

        return ['findings' => $diagnostics->unique($findings), 'blockers' => $blockers];
    }

    /**
     * @param  array{members: list<string>, paths: list<string>}  $context
     * @return array{findings: list<array<string, mixed>>, blockers: list<string>}
     */
    private function captureContextAnalysis(Diagnostics $diagnostics, string $binary, string $member, array $context): array
    {
        $directory = $member === '.' ? $this->project->root : $this->project->root.'/'.$member;
        $relative = '.dune/cache/phpstan/'.hash('sha256', $member);
        $cache = $this->project->root.'/'.$relative;
        foreach ([$relative, $relative.'/cache', $relative.'/cache/resultCache.php', $relative.'/scratch', $relative.'/phpstan.neon', $relative.'/analysis.lock', '.dune/cache/.gitignore'] as $path) {
            if ($this->project->hasSymlink($path)) {
                throw new RuntimeException('Refusing symlinked analysis cache: '.$path);
            }
        }
        if (! is_dir($cache) && ! mkdir($cache, 0700, true) && ! is_dir($cache)) {
            throw new RuntimeException('Cannot create isolated PHPStan cache directory.');
        }
        if (! is_file($this->project->root.'/.dune/cache/.gitignore') && file_put_contents($this->project->root.'/.dune/cache/.gitignore', "*\n") === false) {
            throw new RuntimeException('Cannot ignore generated analysis cache.');
        }
        $lock = fopen($cache.'/analysis.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open PHPStan context lock.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock PHPStan context.');
            }
            $scratch = $cache.'/scratch';
            $this->removeAnalysisScratch($scratch);
            if (! is_dir($cache.'/cache') && ! mkdir($cache.'/cache', 0700)) {
                throw new RuntimeException('Cannot create PHPStan result cache directory.');
            }
            if (! mkdir($scratch, 0700)) {
                throw new RuntimeException('Cannot create PHPStan scratch directory.');
            }
            $evidence = new AnalysisEvidence($this->project)->collect($member, $context['members']);
            $config = $cache.'/phpstan.neon';
            if (file_put_contents($config, $this->installer->analysisProfile($member, $context['members'], true, $evidence)) === false) {
                throw new RuntimeException('Cannot write isolated PHPStan configuration.');
            }
            $command = [PHP_BINARY, $binary, 'analyse', '--configuration='.$config, '--autoload-file='.dirname(__DIR__).'/bin/analysis-autoload.php', '--no-progress', '-vv', '--error-format=dune'];
            $paths = $context['paths'];
            foreach ($evidence['paths'] as $path) {
                if (! array_any($paths, static fn (string $existing): bool => $path === $existing || str_starts_with($path, $existing.'/'))) {
                    $paths[] = $path;
                }
            }
            foreach ($paths as $path) {
                $command[] = $this->project->root.'/'.$path;
            }
            $exit = 0;
            $failure = null;
            try {
                $output = $this->executor->capture($command, $directory, []);
            } catch (ProcessFailure $exception) {
                $failure = $exception;
                $output = $exception->output;
                $exit = $exception->exitStatus;
            }
            try {
                $analysis = $diagnostics->phpstan($output, $exit, $member);
            } catch (Throwable $exception) {
                if ($failure !== null) {
                    throw new RuntimeException($failure->diagnosticDetail().' (invalid PHPStan report: '.$exception->getMessage().')', 0, $exception);
                }

                throw $exception;
            }
            if ($failure !== null) {
                if ($analysis['blockers'] !== []) {
                    $analysis['blockers'][] = $failure->diagnosticDetail();
                } elseif ($failure->errorOutput !== '') {
                    fwrite(STDERR, $failure->errorOutput);
                }
            }
            $analysis['blockers'] = array_map(static fn (string $message): string => 'Composer context '.$member.': '.$message, $analysis['blockers']);

            return $analysis;
        } finally {
            try {
                if (isset($scratch)) {
                    $this->removeAnalysisScratch($scratch);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function removeAnalysisScratch(string $path): void
    {
        if (is_link($path) || (file_exists($path) && ! is_dir($path))) {
            throw new RuntimeException('Unsafe PHPStan scratch directory: '.$path);
        }
        if (! is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }
            if (! ($entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()))) {
                throw new RuntimeException('Cannot remove PHPStan scratch entry: '.$entry->getPathname());
            }
        }
        if (! rmdir($path)) {
            throw new RuntimeException('Cannot remove PHPStan scratch directory: '.$path);
        }
    }

    private function tests(): int
    {
        $arguments = $this->testArguments();
        $binary = $this->pestBinary();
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

            $result = $this->process([PHP_BINARY, $binary, ...$arguments, '--log-junit', $junit]);
            if ($result !== 0) {
                return $result;
            }

            return $this->report($inventory->executionErrors($discovery, $this->readEvidence($junit), $metadata['identities'], $metadata['root'], $metadata['pestRoot'], $metadata['files']));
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
        $files = match ($args[0]) {
            'scaffold:focused' => count($args) === 3 ? $scaffolder->focusedPackage($args[1], $args[2]) : throw new RuntimeException('Supply a package source root and provider name.'),
            'scaffold:feature' => count($args) === 3 ? $scaffolder->feature($args[1], $args[2]) : throw new RuntimeException('Supply a source root and feature name.'),
            default => throw new RuntimeException('Unknown scaffold command.'),
        };

        return $this->output($scaffolder->plan($files, $apply));
    }

    /** @return array{root: ?string, pestRoot: ?string, files: array<string, mixed>, identities: array<string, mixed>} */
    private function captureDiscovery(string $binary, string $xml, string $map): array
    {
        $this->executor->capture([PHP_BINARY, '-d', 'auto_prepend_file='.dirname(__DIR__).'/bin/test-discovery.php', $binary, '--no-tia', '--list-tests-xml', $xml, '--colors=never'], $this->project->root, ['DUNE_TEST_DISCOVERY_MAP' => $map, 'DUNE_TEST_DISCOVERY_AUTOLOAD' => $this->vendorPath().'/autoload.php']);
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

    private function pestRootPath(): ?string
    {
        $autoload = realpath($this->vendorPath().'/autoload.php');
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
        $binary = $this->pestBinary();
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
        $binary = $this->pestBinary();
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
        $status = $this->process([PHP_BINARY, $binary, ...$arguments, '--shard='.$selection, '--log-junit', $junit]);
        $receipt = [
            'schema' => 1,
            'root' => $this->project->root,
            'pestRoot' => $this->pestRootPath(),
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

    private function vendorPath(): string
    {
        $vendor = ComposerInstallation::vendorDirectory($this->project->manifest()) ?? throw new RuntimeException('Invalid Composer vendor directory.');

        return $this->project->root.'/'.$vendor;
    }

    private function pestBinary(): string
    {
        $binary = $this->vendorPath().'/bin/pest';
        if (! is_file($binary)) {
            throw new RuntimeException('Missing tool: pest. Run composer install.');
        }

        return $binary;
    }

    /** @return list<array<string, mixed>> */
    private function inventory(): array
    {
        $result = [];
        $catalogs = new CatalogSet($this->project);
        foreach ($catalogs->catalogs as $catalog) {
            $owners = $catalog->owners;
            ksort($owners, SORT_STRING);
            $exports = array_keys($catalog->exports);
            sort($exports, SORT_STRING);
            $member = Project::memberForPath($catalog->source['path'], $catalogs->members);
            $result[] = [...$catalog->source, 'member' => $member, 'package' => $catalogs->coordinates[$member]['package'], 'member_application' => $catalogs->coordinates[$member]['application'], 'declared_local_dependencies' => $catalogs->declaredDependencies[$member], 'installed_local_dependency_evidence' => $catalogs->installedDependencies[$member], 'possible_composer_contexts' => $catalogs->contextMembership($member, false), 'observed_composer_contexts' => $catalogs->contextMembership($member, true), 'domains' => $catalogs->domainsForPath($catalog->source['path']), 'modular' => $catalog->modular(), 'features' => $catalog->features, 'exports' => $exports, 'owners' => $owners, 'focused_feature' => $catalog->rootFeature];
        }
        usort($result, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));

        return $result;
    }

    private function cacheCheck(string $root): int
    {
        $tempDir = sys_get_temp_dir().'/dune-cache-'.bin2hex(random_bytes(16));
        if (! mkdir($tempDir, 0700)) {
            throw new RuntimeException('Cannot create temporary cache verification directory.');
        }
        $tempDir = realpath($tempDir) ?: $tempDir;
        $environment = [
            'APP_ROUTES_CACHE' => $tempDir.'/routes.php',
            'APP_CONFIG_CACHE' => $tempDir.'/config.php',
            'APP_SERVICES_CACHE' => $tempDir.'/services.php',
            'APP_PACKAGES_CACHE' => $tempDir.'/packages.php',
        ];
        $beforeEnvironment = [
            ...$environment,
            'APP_SERVICES_CACHE' => $tempDir.'/before-services.php',
            'APP_PACKAGES_CACHE' => $tempDir.'/before-packages.php',
        ];
        $result = 0;
        try {
            $routeCommand = $this->routeSnapshotCommand($root);
            $before = RouteSnapshot::decode($this->captureRawRoutes($root, $beforeEnvironment, $routeCommand));
            $result = $this->artisan($root, ['config:cache'], $environment);
            if ($result === 0 && (! is_file($environment['APP_CONFIG_CACHE']) || is_link($environment['APP_CONFIG_CACHE']))) {
                throw new RuntimeException('Config cache verification did not write the isolated config cache.');
            }
            $routesCached = false;
            if ($result === 0 && $before !== []) {
                $result = $this->artisan($root, ['route:cache'], $environment);
                if ($result === 0 && (! is_file($environment['APP_ROUTES_CACHE']) || is_link($environment['APP_ROUTES_CACHE']))) {
                    throw new RuntimeException('Route cache verification did not write the isolated route cache.');
                }
                $routesCached = $result === 0;
            }
            if ($result === 0) {
                $after = RouteSnapshot::decode($this->captureRawRoutes($root, $environment, $routeCommand));
                $comparison = RouteSnapshot::compare($before, $after);
                $this->output([...$comparison, 'routesCached' => $routesCached]);
                $result = $comparison['same'] ? 0 : 1;
            }
        } finally {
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

        return $result;
    }

    private function routesSnapshot(string $root): int
    {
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
    private function captureRawRoutes(string $root, array $environment, array $command): string
    {
        $autoload = $this->routeSnapshotAutoload($root);
        if ($autoload !== null) {
            $environment['DUNE_ROUTE_SNAPSHOT_AUTOLOAD'] = $autoload;
        }

        return $this->executor->capture($command, $root, $environment);
    }

    private function routeSnapshotAutoload(string $root): ?string
    {
        $manifest = new Project($root)->manifest();
        $vendor = ComposerInstallation::vendorDirectory($manifest);
        $candidate = $vendor === null ? null : $root.'/'.$vendor.'/autoload.php';

        return $candidate !== null && is_file($candidate) ? $candidate : null;
    }

    /** @return list<string> */
    private function routeSnapshotCommand(string $root): array
    {
        if (is_file($root.'/bootstrap/app.php') && $this->routeSnapshotAutoload($root) !== null) {
            return [PHP_BINARY, '-d', 'auto_prepend_file='.dirname(__DIR__).'/bin/route-snapshot.php', 'artisan', 'route:list', '--json', '-vv'];
        }

        return [PHP_BINARY, 'artisan', 'route:list', '--json', '-vv'];
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string|false>  $environment
     */
    private function artisan(string $root, array $args, array $environment): int
    {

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
