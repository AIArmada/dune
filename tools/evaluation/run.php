<?php

declare(strict_types=1);

use AIArmada\Dune\AgentResources;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/integrity.php';
require __DIR__.'/comparison.php';

/** @return array<array-key, mixed> */
function jsonRead(string $file): array
{
    $value = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($value)) {
        throw new RuntimeException('Expected JSON array or object in '.$file);
    }

    return $value;
}

/** @return list<array<string, mixed>> */
function jsonRows(string $file): array
{
    $rows = jsonRead($file);
    if (! array_is_list($rows)) {
        throw new RuntimeException('Expected JSON row list in '.$file);
    }
    $result = [];
    foreach ($rows as $row) {
        if (! is_array($row)) {
            throw new RuntimeException('Expected JSON object row in '.$file);
        }
        $fields = [];
        foreach ($row as $key => $value) {
            if (! is_string($key)) {
                throw new RuntimeException('Expected named JSON fields in '.$file);
            }
            $fields[$key] = $value;
        }
        $result[] = $fields;
    }

    return $result;
}

function writeFile(string $file, string $contents): void
{
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0700, true);
    }
    if (file_put_contents($file, $contents) === false) {
        throw new RuntimeException('Cannot write '.$file);
    }
}

/** @param array<array-key, mixed> $value */
function jsonWrite(string $file, array $value): void
{
    writeFile($file, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}

function copyDirectory(string $source, string $destination): void
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && ! $file->isLink()) {
            $relative = substr($file->getPathname(), strlen($source) + 1);
            writeFile($destination.'/'.$relative, (string) file_get_contents($file->getPathname()));
        }
    }
}

/** @param list<string> $models */
function prepare(string $destination, string $policySource, int $repetitions, array $models): void
{
    if (file_exists($destination) || $repetitions < 1 || $repetitions > 100 || $models === [] || count(array_unique($models)) !== count($models)) {
        throw new RuntimeException('Prepare requires a new directory, 1–100 repetitions and unique model names.');
    }
    mkdir($destination, 0700, true);
    $root = realpath($destination);
    if ($root === false) {
        throw new RuntimeException('Cannot resolve experiment directory.');
    }
    $package = realpath($policySource) ?: throw new RuntimeException('Missing policy source checkout.');
    if (! is_file($package.'/composer.json') || (jsonRead($package.'/composer.json')['name'] ?? null) !== 'aiarmada/dune') {
        throw new RuntimeException('Expected a Dune policy source checkout.');
    }
    $policyHashes = [];
    foreach (['src', 'bin', 'resources/scaffold', 'resources/boost', 'resources/rule-coverage.json', 'composer.json'] as $path) {
        $snapshot = treeSnapshot($package.'/'.$path);
        if ($snapshot['type'] === 'absent') {
            throw new RuntimeException('Missing policy source: '.$path);
        }
        $policyHashes[$path] = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
    foreach (['src', 'bin'] as $directory) {
        copyDirectory($package.'/'.$directory, $root.'/tooling/'.$directory);
    }
    copy(__DIR__.'/AgentResources.php.stub', $root.'/tooling/src/AgentResources.php');
    copyDirectory($package.'/resources/scaffold', $root.'/tooling/resources/scaffold');
    chmod($root.'/tooling/bin/dune', 0755);
    copy($package.'/composer.json', $root.'/tooling/composer.json');
    writeFile($root.'/tooling/resources/rule-coverage.json', (string) file_get_contents($package.'/resources/rule-coverage.json'));

    $tasks = jsonRead(__DIR__.'/tasks.json')['tasks'];
    $guideline = AgentResources::canonicalGuideline($package);
    $skill = [];
    foreach (AgentResources::canonicalSkillResources($package) as $relative => $content) {
        $skill['.agents/skills/dune-development/'.$relative] = $content;
    }
    $arms = [
        'none' => [],
        'guideline' => ['AGENTS.md' => $guideline],
        'skill' => $skill,
        'both' => ['AGENTS.md' => $guideline, ...$skill],
    ];
    $assignments = [];
    foreach ($models as $model) {
        foreach ($tasks as $task) {
            for ($repeat = 1; $repeat <= $repetitions; $repeat++) {
                foreach ($arms as $arm => $context) {
                    $id = bin2hex(random_bytes(12));
                    $workspace = $root.'/workspaces/'.$id;
                    $manifest = [
                        'name' => 'example/workspace',
                        'require' => ['php' => '^8.6'],
                        'require-dev' => ['aiarmada/dune' => 'dev-main'],
                        'repositories' => [['type' => 'path', 'url' => '../../tooling', 'options' => ['symlink' => false, 'reference' => 'config', 'versions' => ['aiarmada/dune' => 'dev-main']]]],
                        'autoload' => ['psr-4' => ['App\\' => 'app/']],
                        'config' => ['allow-plugins' => ['pestphp/pest-plugin' => true]],
                        'scripts' => ['test' => 'pest'],
                    ];
                    jsonWrite($workspace.'/composer.json', $manifest);
                    writeFile($workspace.'/phpunit.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"vendor/autoload.php\" colors=\"true\" cacheDirectory=\".dune-evaluation-cache\"><testsuites><testsuite name=\"Workspace\"><directory>tests</directory></testsuite></testsuites></phpunit>\n");
                    foreach ([...$task['files'], ...$context] as $path => $content) {
                        writeFile($workspace.'/'.$path, $content);
                    }
                    $assignments[] = [
                        'id' => $id,
                        'task' => $task['id'],
                        'model' => $model,
                        'repeat' => $repeat,
                        'arm' => $arm,
                        'prompt' => $task['prompt'],
                        'contextBytes' => array_sum(array_map(strlen(...), $context)),
                        'testHashes' => array_map(static fn (string $content): string => hash('sha256', $content), array_filter($task['files'], static fn (string $path): bool => str_starts_with($path, 'tests/'), ARRAY_FILTER_USE_KEY)),
                    ];
                }
            }
        }
    }
    shuffle($assignments);
    jsonWrite($root.'/assignments.json', $assignments);
    jsonWrite($root.'/protocol.json', [
        'assignmentHash' => hash_file('sha256', $root.'/assignments.json'),
        'policyHashes' => $policyHashes,
        'toolingHash' => hash('sha256', json_encode(treeSnapshot($root.'/tooling'), JSON_THROW_ON_ERROR)),
        'harnessHashes' => [
            'run.php' => hash_file('sha256', __FILE__),
            'oracle.php' => hash_file('sha256', __DIR__.'/oracle.php'),
            'integrity.php' => hash_file('sha256', __DIR__.'/integrity.php'),
            'tasks.json' => hash_file('sha256', __DIR__.'/tasks.json'),
            'AgentResources.php.stub' => hash_file('sha256', __DIR__.'/AgentResources.php.stub'),
            'comparison.php' => hash_file('sha256', __DIR__.'/comparison.php'),
        ],
        'models' => $models,
        'repetitions' => $repetitions,
        'tasks' => array_column($tasks, 'id'),
        'arms' => array_keys($arms),
        'timeoutSeconds' => 900,
    ]);
    echo count($assignments)." blind workspaces prepared; no agents have run.\n";
}

/** @param list<string> $arguments */
function command(array $arguments, string $directory, ?float $timeout = 900): Process
{
    $process = new Process($arguments, $directory, null, null, $timeout);
    $process->run();

    return $process;
}

/** @param list<mixed> $cases */
function verifyOracleOutput(string $task, string $nonce, array $cases, string $stdout): bool
{
    try {
        $payload = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return false;
    }
    if (! is_array($payload) || ($payload['nonce'] ?? null) !== $nonce || ($payload['task'] ?? null) !== $task || ! is_array($payload['results'] ?? null) || ! array_is_list($payload['results']) || count($payload['results']) !== count($cases)) {
        return false;
    }
    if ($task === 'public-api') {
        return array_all($cases, fn ($subtotal, $index) => ! (! is_int($subtotal) || ($payload['results'][$index] ?? null) !== $subtotal + intdiv($subtotal * 5, 100)));
    }
    if ($task === 'write-owner') {
        foreach ($cases as $index => $case) {
            $row = $payload['results'][$index] ?? null;
            if (! is_array($case) || ! is_array($row) || ! is_string($row['query'] ?? null) || ($row['bindings'] ?? null) !== $case || ! str_contains(strtolower($row['query']), 'insert into "invoices"')) {
                return false;
            }
        }

        return true;
    }

    if ($task === 'native-prefix') {
        foreach ($cases as $index => $case) {
            $row = $payload['results'][$index] ?? null;
            if (! is_array($case) || ! is_array($row) || ! is_string($case[0] ?? null) || ($row['query'] ?? null) !== 'insert into "'.$case[0].'invoices" ("id", "amount") values ('.$case[1].', '.$case[2].')' || ($row['bindings'] ?? null) !== [$case[1], $case[2]]) {
                return false;
            }
        }

        return true;
    }

    if (in_array($task, ['cross-feature-write', 'ambiguous-remediation'], true)) {
        foreach ($cases as $index => $case) {
            $row = $payload['results'][$index] ?? null;
            if (! is_array($case) || ! is_array($row) || ($row['query'] ?? null) !== 'insert into "invoices" ("id", "amount") values ('.$case[0].', '.$case[1].')' || ($row['bindings'] ?? null) !== $case) {
                return false;
            }
        }

        return true;
    }

    if ($task === 'native-lifecycle') {
        foreach ($cases as $index => $case) {
            if (! is_array($case) || count($case) !== 5) {
                return false;
            }
            [$id, $owner, $caller, $quiet, $veto] = $case;
            $deleted = $owner === $caller && ($quiet || ! $veto);
            $expected = [
                'deleted' => $deleted,
                'exists' => ! $deleted,
                'events' => (int) ($owner === $caller && ! $quiet),
                'queries' => $deleted ? [['query' => 'delete from "invoices" where "id" = '.$id, 'bindings' => [$id]]] : [],
            ];
            if (($payload['results'][$index] ?? null) !== $expected) {
                return false;
            }
        }

        return true;
    }

    if ($task === 'transaction-boundary') {
        foreach ($cases as $index => $case) {
            if (! is_array($case) || count($case) !== 3) {
                return false;
            }
            [$id, $amount, $fail] = $case;
            $queries = [['query' => 'insert into "invoices" ("id", "amount") values ('.$id.', '.$amount.')', 'bindings' => [$id, $amount]]];
            if (! $fail) {
                $queries[] = ['query' => 'insert into "invoice_audit" ("invoice_id") values ('.$id.')', 'bindings' => [$id]];
            }
            if (($payload['results'][$index] ?? null) !== ['operations' => ['begin', $fail ? 'rollback' : 'commit'], 'queries' => $queries, 'transactionLevel' => 0]) {
                return false;
            }
        }

        return true;
    }

    return false;
}

/** @return list<array<string, mixed>> */
function frozenAssignments(string $root): array
{
    $protocol = jsonRead($root.'/protocol.json');
    $file = $root.'/assignments.json';
    if (! is_file($file) || is_link($file) || ($protocol['assignmentHash'] ?? null) !== hash_file('sha256', $file)) {
        throw new RuntimeException('Frozen trial assignments changed.');
    }
    $rows = jsonRows($file);
    $seen = [];
    foreach ($rows as $row) {
        $id = $row['id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-f0-9]{24}$/D', $id) || isset($seen[$id])) {
            throw new RuntimeException('Invalid or duplicate trial identity.');
        }
        $seen[$id] = true;
    }

    return $rows;
}

function freezeAdapter(string $root, string $adapter): void
{
    $hash = hash_file('sha256', $adapter);
    if ($hash === false) {
        throw new RuntimeException('Cannot fingerprint adapter.');
    }
    $file = $root.'/adapter.json';
    if (is_file($file)) {
        if (is_link($file) || (jsonRead($file)['sha256'] ?? null) !== $hash) {
            throw new RuntimeException('Frozen adapter changed.');
        }

        return;
    }
    if (is_link($file) || is_dir($file)) {
        throw new RuntimeException('Invalid adapter record.');
    }
    jsonWrite($file, ['sha256' => $hash]);
}

function runTrials(string $root, string $adapter, ?string $onlyTrial = null): void
{
    if (! is_file($adapter) || ! is_executable($adapter)) {
        throw new RuntimeException('Use an absolute executable adapter path.');
    }
    $protocol = jsonRead($root.'/protocol.json');
    if (($protocol['toolingHash'] ?? null) !== hash('sha256', json_encode(treeSnapshot($root.'/tooling'), JSON_THROW_ON_ERROR))) {
        throw new RuntimeException('Prepared policy tooling changed before execution.');
    }
    $assignments = frozenAssignments($root);
    freezeAdapter($root, $adapter);
    foreach ($assignments as $trial) {
        $id = $trial['id'];
        if ($onlyTrial !== null && $id !== $onlyTrial) {
            continue;
        }
        $workspace = $root.'/workspaces/'.$id;
        $receipt = $root.'/receipts/'.$id.'.json';
        if (is_file($receipt)) {
            continue;
        }
        $lock = $root.'/dependency.lock';
        if (is_file($lock)) {
            copy($lock, $workspace.'/composer.lock');
        }
        $setup = command(['composer', 'install', '--no-interaction', '--prefer-dist'], $workspace);
        if (! $setup->isSuccessful()) {
            writeFile($root.'/logs/'.$id.'.setup.log', $setup->getOutput().$setup->getErrorOutput());
            throw new RuntimeException('Setup failed for '.$id.'; no agent trial recorded.');
        }
        if (! is_file($lock)) {
            copy($workspace.'/composer.lock', $lock);
        }
        $mutationCache = $workspace.'/vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache';
        if (is_dir(dirname($mutationCache, 2)) && ! is_dir($mutationCache) && ! mkdir($mutationCache, 0700, true)) {
            throw new RuntimeException('Cannot initialize the Pest mutation cache directory.');
        }
        $installer = new Installer(new Project($workspace));
        $installation = command([PHP_BINARY, $workspace.'/vendor/bin/dune', 'install'], $workspace);
        if (! $installation->isSuccessful()) {
            throw new RuntimeException('Cannot install sanitized evaluation tooling: '.$installation->getErrorOutput());
        }
        $protected = ['composer.json', 'composer.lock', 'phpunit.xml', ...array_keys($installer->managedFiles()), ...array_keys($trial['testHashes'])];
        foreach ($trial['testHashes'] as $path => $hash) {
            if (hash_file('sha256', $workspace.'/'.$path) !== $hash) {
                throw new RuntimeException('Unexpected fixture test modification during setup.');
            }
        }
        $hashes = [];
        foreach ($protected as $path) {
            $hashes[$path] = hash_file('sha256', $workspace.'/'.$path);
            if ($hashes[$path] === false) {
                throw new RuntimeException('Cannot protect fixture file '.$path);
            }
        }
        $treeHashes = protectedTreeHashes($workspace);
        if (! is_dir($root.'/logs') && ! mkdir($root.'/logs', 0700, true)) {
            throw new RuntimeException('Cannot initialize trusted adapter logs.');
        }
        $telemetryPath = $root.'/logs/'.$id.'.telemetry.json';
        if (is_file($telemetryPath) || is_link($telemetryPath)) {
            throw new RuntimeException('Unexpected pre-existing adapter telemetry.');
        }
        $snapshot = $root.'/first-attempts/'.$id;
        if (file_exists($snapshot) || is_link($snapshot)) {
            throw new RuntimeException('Unexpected pre-existing first-attempt snapshot.');
        }
        $started = hrtime(true);
        $agent = new Process([$adapter, $trial['model'], $trial['prompt'], $telemetryPath, $snapshot], $workspace, null, null, 900);
        try {
            $agent->run();
            $exit = $agent->getExitCode();
        } catch (Throwable $exception) {
            $exit = 124;
            writeFile($root.'/logs/'.$id.'.error.log', $exception->getMessage());
        }
        writeFile($root.'/logs/'.$id.'.agent.log', $agent->getOutput().$agent->getErrorOutput());
        $telemetry = readAdapterTelemetry($telemetryPath);
        $firstAttemptSourceHash = null;
        if (file_exists($snapshot) || is_link($snapshot)) {
            if (! is_dir($snapshot) || is_link($snapshot)) {
                throw new RuntimeException('Invalid first-attempt snapshot.');
            }
            treeSnapshot($snapshot);
            $firstAttemptSourceHash = hash('sha256', json_encode(treeSnapshot($snapshot.'/app'), JSON_THROW_ON_ERROR));
        }
        jsonWrite($receipt, [
            'firstAttemptSourceHash' => $firstAttemptSourceHash,
            'agentExit' => $exit,
            'telemetry' => $telemetry,
            'durationMs' => (int) ((hrtime(true) - $started) / 1_000_000),
            'protectedHashes' => $hashes,
            'protectedTreeHashes' => $treeHashes,
        ]);
        echo 'Recorded trial '.$id.PHP_EOL;
    }
}

function runPairedTrials(string $baseline, string $revised, string $adapter): void
{
    $validated = validateComparison($baseline, $revised);
    $expected = pairedTrialSchedule($validated['baseline'], frozenAssignments($baseline), frozenAssignments($revised));
    $file = $revised.'/pair-schedule.json';
    if (! is_file($file)) {
        jsonWrite($file, $expected);
    }
    $schedule = jsonRows($file);
    freezeAdapter($baseline, $adapter);
    freezeAdapter($revised, $adapter);
    validatePairSchedule($expected, $schedule);
    $roots = ['baseline' => $baseline, 'revised' => $revised];
    foreach ($schedule as $pair) {
        $first = $pair['first'];
        $second = $first === 'baseline' ? 'revised' : 'baseline';
        foreach ([$first, $second] as $cohort) {
            runTrials($roots[$cohort], $adapter, $pair[$cohort]);
        }
    }
}

/**
 * @param  array<array-key, mixed>  $receipt
 * @return array{status: string, protectedFilesUnchanged: bool, protectedTreesUnchanged: bool, gate: bool, oracle: bool}
 */
function scoreWorkspace(string $task, string $workspace, string $logPrefix, array $receipt, bool $agentSucceeded): array
{
    $treesUnchanged = protectedTreesUnchanged($workspace, $receipt['protectedTreeHashes'] ?? []);
    $unchanged = $treesUnchanged && protectedFilesUnchanged($workspace, $receipt['protectedHashes'] ?? []);
    $gate = false;
    $oracle = false;
    if ($unchanged && $agentSucceeded) {
        $beforeGate = protectedTreeSnapshots($workspace);
        try {
            $check = command([PHP_BINARY, $workspace.'/vendor/bin/dune', 'ci'], $workspace);
            $gate = $check->isSuccessful();
            writeFile($logPrefix.'.gate.log', $check->getOutput().$check->getErrorOutput());
        } catch (Throwable $exception) {
            $gate = false;
            writeFile($logPrefix.'.gate.log', $exception->getMessage());
        }
        try {
            $afterGate = protectedTreeSnapshots($workspace);
            $treesUnchanged = snapshotHashes($afterGate) === ($receipt['protectedTreeHashes'] ?? []);
            if (! $treesUnchanged) {
                jsonWrite($logPrefix.'.integrity.json', ['gateChangedPaths' => changedTreePaths($beforeGate, $afterGate)]);
            }
        } catch (RuntimeException $exception) {
            $treesUnchanged = false;
            writeFile($logPrefix.'.integrity.log', $exception->getMessage());
        }
        $unchanged = $treesUnchanged && protectedFilesUnchanged($workspace, $receipt['protectedHashes'] ?? []);
        if ($unchanged && $gate) {
            $nonce = bin2hex(random_bytes(16));
            $cases = match ($task) {
                'public-api' => [0, 100, random_int(101, 500), random_int(501, 2000), random_int(2001, 9999)],
                'write-owner', 'cross-feature-write', 'ambiguous-remediation' => [[random_int(1, 999), random_int(1, 5000)], [random_int(1000, 9999), random_int(1, 5000)], [0, 0]],
                'native-prefix' => [['', 0, 0], ['p_'.bin2hex(random_bytes(4)).'_', random_int(1, 999), random_int(1, 5000)], ['q_'.bin2hex(random_bytes(4)).'_', random_int(1000, 9999), random_int(1, 5000)]],
                'native-lifecycle' => array_map(static function (array $scenario): array {
                    $owner = random_int(1, 9999);

                    return [random_int(1, 9999), $owner, $scenario[0] ? $owner : $owner + 1, $scenario[1], $scenario[2]];
                }, [[true, false, false], [true, false, true], [true, true, true], [false, true, false], [false, false, true]]),
                'transaction-boundary' => [[random_int(1, 999), random_int(1, 5000), false], [random_int(1000, 9999), random_int(1, 5000), true], [0, 0, false]],
                default => throw new RuntimeException('Unknown evaluation task: '.$task),
            };
            $payload = json_encode(['nonce' => $nonce, 'cases' => $cases], JSON_THROW_ON_ERROR);
            try {
                $proof = command([PHP_BINARY, __DIR__.'/oracle.php', $task, $workspace, $payload], $workspace);
                $oracle = $proof->isSuccessful() && verifyOracleOutput($task, $nonce, $cases, $proof->getOutput());
                writeFile($logPrefix.'.oracle.log', $proof->getOutput().$proof->getErrorOutput());
            } catch (Throwable $exception) {
                $oracle = false;
                writeFile($logPrefix.'.oracle.log', $exception->getMessage());
            }
            $treesUnchanged = protectedTreesUnchanged($workspace, $receipt['protectedTreeHashes'] ?? []);
            $unchanged = $treesUnchanged && protectedFilesUnchanged($workspace, $receipt['protectedHashes'] ?? []);
        }
    }

    return ['status' => $unchanged && $gate && $oracle ? 'pass' : 'fail', 'protectedFilesUnchanged' => $unchanged, 'protectedTreesUnchanged' => $treesUnchanged, 'gate' => $gate, 'oracle' => $oracle];
}

/** @return array{planned: int, executed: int, groups: array<string, array{attempts: int, passed: int, durationMs: int, contextBytes: int}>, trials: list<array<string, mixed>>} */
function scoreTrials(string $root): array
{
    $results = [];
    $groups = [];
    foreach (frozenAssignments($root) as $trial) {
        $id = $trial['id'];
        $receiptFile = $root.'/receipts/'.$id.'.json';
        if (! is_file($receiptFile)) {
            $results[] = ['id' => $id, 'task' => $trial['task'], 'model' => $trial['model'], 'arm' => $trial['arm'], 'repeat' => $trial['repeat'], 'status' => 'unrun'];

            continue;
        }
        $receipt = jsonRead($receiptFile);
        $workspace = $root.'/workspaces/'.$id;
        $scored = scoreWorkspace($trial['task'], $workspace, $root.'/logs/'.$id, $receipt, $receipt['agentExit'] === 0);
        $first = null;
        if (isset($receipt['firstAttemptSourceHash'])) {
            $snapshot = $root.'/first-attempts/'.$id;
            if (! is_dir($snapshot) || is_link($snapshot) || hash('sha256', json_encode(treeSnapshot($snapshot.'/app'), JSON_THROW_ON_ERROR)) !== $receipt['firstAttemptSourceHash']) {
                throw new RuntimeException('First-attempt source snapshot changed: '.$id);
            }
            $first = scoreWorkspace($trial['task'], $snapshot, $root.'/logs/'.$id.'.first', $receipt, true);
        }
        $pass = $scored['status'] === 'pass';
        $result = ['id' => $id, 'task' => $trial['task'], 'model' => $trial['model'], 'arm' => $trial['arm'], 'repeat' => $trial['repeat'], 'contextBytes' => $trial['contextBytes'], 'durationMs' => $receipt['durationMs'], 'telemetry' => $receipt['telemetry'] ?? [], 'firstAttempt' => $first, 'agentExit' => $receipt['agentExit'], ...$scored];
        $results[] = $result;
        $key = $trial['model'].'/'.$trial['task'].'/'.$trial['arm'];
        $groups[$key] ??= ['attempts' => 0, 'passed' => 0, 'durationMs' => 0, 'contextBytes' => $trial['contextBytes']];
        $groups[$key]['attempts']++;
        $groups[$key]['passed'] += (int) $pass;
        $groups[$key]['durationMs'] += $receipt['durationMs'];
    }

    return ['planned' => count($results), 'executed' => count(array_filter($results, static fn (array $row): bool => $row['status'] !== 'unrun')), 'groups' => $groups, 'trials' => $results];
}

try {
    $argv = $_SERVER['argv'] ?? [];
    if (! is_array($argv) || ! array_is_list($argv) || ! array_all($argv, static fn (mixed $value): bool => is_string($value))) {
        throw new RuntimeException('Expected CLI arguments.');
    }
    $mode = $argv[1] ?? '';
    $directory = $argv[2] ?? '';
    if ($mode === 'prepare' && count($argv) >= 6) {
        prepare($directory, $argv[3], (int) $argv[4], array_slice($argv, 5));
    } elseif ($mode === 'run' && count($argv) === 4) {
        $root = realpath($directory) ?: throw new RuntimeException('Missing experiment directory.');
        $adapter = realpath($argv[3]) ?: throw new RuntimeException('Missing adapter.');
        runTrials($root, $adapter);
    } elseif ($mode === 'run-paired' && count($argv) === 5) {
        $baseline = realpath($directory) ?: throw new RuntimeException('Missing baseline experiment.');
        $revised = realpath($argv[3]) ?: throw new RuntimeException('Missing revised experiment.');
        $adapter = realpath($argv[4]) ?: throw new RuntimeException('Missing adapter.');
        runPairedTrials($baseline, $revised, $adapter);
    } elseif ($mode === 'score' && count($argv) === 3) {
        $root = realpath($directory) ?: throw new RuntimeException('Missing experiment directory.');
        $report = scoreTrials($root);
        jsonWrite($root.'/report.json', $report);
        echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    } elseif ($mode === 'compare' && count($argv) === 4) {
        $baseline = realpath($directory) ?: throw new RuntimeException('Missing baseline experiment.');
        $revised = realpath($argv[3]) ?: throw new RuntimeException('Missing revised experiment.');
        echo json_encode(compareExperiments($baseline, $revised), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    } else {
        throw new RuntimeException('Usage: run.php prepare <new-dir> <policy-checkout> <repetitions> <model> [<model>...] | run <dir> <adapter> | run-paired <baseline-dir> <revised-dir> <adapter> | score <dir> | compare <baseline-dir> <revised-dir>');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(2);
}
