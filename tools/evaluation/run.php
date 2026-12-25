<?php

declare(strict_types=1);

use AIArmada\Dune\AgentResources;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/integrity.php';

function assertNoDuplicateJsonKeys(string $contents, string $label): void
{
    if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:,]~s', $contents, $matches) === false) {
        throw new RuntimeException('Cannot verify JSON keys in '.$label);
    }
    $stack = [];
    $tokens = $matches[0];
    foreach ($tokens as $index => $token) {
        if ($token === '{' || $token === '[') {
            $stack[] = [];

            continue;
        }
        if ($token === '}' || $token === ']') {
            array_pop($stack);

            continue;
        }
        if (! str_starts_with($token, '"') || ($tokens[$index + 1] ?? null) !== ':') {
            continue;
        }
        $key = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
        $depth = array_key_last($stack);
        if (! is_string($key) || $depth === null) {
            throw new RuntimeException('Invalid JSON key in '.$label);
        }
        if (isset($stack[$depth][$key])) {
            throw new RuntimeException('Duplicate JSON key '.$key.' in '.$label);
        }
        $stack[$depth][$key] = true;
    }
}

/** @return array<array-key, mixed> */
function decodeJson(string $contents, string $label): array
{
    assertNoDuplicateJsonKeys($contents, $label);
    $value = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($value)) {
        throw new RuntimeException('Expected JSON array or object in '.$label);
    }

    return $value;
}

/** @return array<array-key, mixed> */
function jsonRead(string $file): array
{
    return decodeJson(regularFileContents($file, 'evaluation JSON file'), $file);
}

function writeFile(string $file, string $contents): void
{
    if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0700, true)) {
        throw new RuntimeException('Cannot create directory for '.$file);
    }
    if (file_put_contents($file, $contents) === false) {
        throw new RuntimeException('Cannot write '.$file);
    }
}

/** @param array<array-key, mixed> $value */
function jsonEncode(array $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
}

/** @param array<array-key, mixed> $value */
function jsonWrite(string $file, array $value): void
{
    writeFile($file, jsonEncode($value));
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

/** @return array{commit: ?string, clean: bool} */
function gitProvenance(string $package): array
{
    $commit = new Process(['git', '-C', $package, 'rev-parse', 'HEAD']);
    $commit->run();
    $head = $commit->isSuccessful() ? trim($commit->getOutput()) : '';
    $status = new Process(['git', '-C', $package, 'status', '--porcelain']);
    $status->run();

    return [
        'commit' => preg_match('/^[a-f0-9]{40,64}$/D', $head) === 1 ? $head : null,
        'clean' => $status->isSuccessful() && trim($status->getOutput()) === '',
    ];
}

/** @param array<array-key, mixed> $value */
function canonicalJson(array $value): string
{
    $canonical = static function (mixed $item) use (&$canonical): mixed {
        if (is_array($item)) {
            if (! array_is_list($item)) {
                ksort($item, SORT_STRING);
            }

            return array_map($canonical, $item);
        }

        return $item;
    };

    return json_encode($canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/** @param array<string, mixed> $protocol */
function protocolCanonicalHash(array $protocol): string
{
    return hash('sha256', canonicalJson($protocol));
}

/**
 * @param  array<array-key, mixed>  $protocol
 * @param  list<string>  $models
 */
function validateProtocol(array $protocol, array $models, int $repetitions): void
{
    foreach (['modelSnapshots', 'allowedTools', 'budgets', 'sampleSize', 'stoppingThresholds', 'isolationProfile'] as $key) {
        if (! array_key_exists($key, $protocol)) {
            throw new RuntimeException('Evaluation protocol is missing '.$key.'.');
        }
    }
    $snapshots = $protocol['modelSnapshots'];
    if (! is_array($snapshots) || array_is_list($snapshots)) {
        throw new RuntimeException('Evaluation protocol modelSnapshots must be an object.');
    }
    $snapshotModels = array_keys($snapshots);
    sort($snapshotModels, SORT_STRING);
    $expectedModels = $models;
    sort($expectedModels, SORT_STRING);
    if ($snapshotModels !== $expectedModels) {
        throw new RuntimeException('Evaluation protocol modelSnapshots must match the requested models.');
    }
    foreach ($snapshots as $snapshot) {
        if (! is_string($snapshot) || trim($snapshot) === '') {
            throw new RuntimeException('Evaluation protocol modelSnapshots values must be non-empty strings.');
        }
    }
    $tools = $protocol['allowedTools'];
    if (! is_array($tools) || ! array_is_list($tools) || $tools === [] || ! array_all($tools, static fn (mixed $tool): bool => is_string($tool) && trim($tool) !== '')) {
        throw new RuntimeException('Evaluation protocol allowedTools must be a non-empty string list.');
    }
    $budgets = $protocol['budgets'];
    if (! is_array($budgets) || ! is_int($budgets['maxTokens'] ?? null) || $budgets['maxTokens'] < 1 || ! is_int($budgets['maxDurationSeconds'] ?? null) || $budgets['maxDurationSeconds'] < 1 || ! is_int($budgets['maxToolCalls'] ?? null) || $budgets['maxToolCalls'] < 1) {
        throw new RuntimeException('Evaluation protocol budgets must define positive integer maxTokens, maxDurationSeconds and maxToolCalls.');
    }
    $sampleSize = $protocol['sampleSize'];
    if (! is_array($sampleSize) || ! is_int($sampleSize['repetitions'] ?? null) || $sampleSize['repetitions'] !== $repetitions) {
        throw new RuntimeException('Evaluation protocol sampleSize.repetitions must match the prepared repetitions.');
    }
    if (! is_array($protocol['stoppingThresholds']) || $protocol['stoppingThresholds'] === []) {
        throw new RuntimeException('Evaluation protocol stoppingThresholds must be a non-empty object or list.');
    }
    if (! is_string($protocol['isolationProfile']) || trim($protocol['isolationProfile']) === '') {
        throw new RuntimeException('Evaluation protocol isolationProfile must be a non-empty string.');
    }
}

/**
 * @param  list<string>  $models
 * @return array{protocol: array<string, mixed>, hash: string}
 */
function readProtocol(string $path, array $models, int $repetitions): array
{
    $protocol = decodeJson(regularFileContents($path, 'evaluation protocol'), $path);
    validateProtocol($protocol, $models, $repetitions);

    return ['protocol' => $protocol, 'hash' => protocolCanonicalHash($protocol)];
}

function relativeDirectoryPath(string $from, string $to): string
{
    $fromParts = array_values(array_filter(explode('/', trim($from, '/')), static fn (string $part): bool => $part !== ''));
    $toParts = array_values(array_filter(explode('/', trim($to, '/')), static fn (string $part): bool => $part !== ''));
    $common = 0;
    while (isset($fromParts[$common], $toParts[$common]) && $fromParts[$common] === $toParts[$common]) {
        $common++;
    }
    $relative = str_repeat('../', count($fromParts) - $common).implode('/', array_slice($toParts, $common));

    return $relative === '' ? '.' : $relative;
}

/** @param list<string> $models */
function prepare(string $controlInput, string $workspacesInput, int $repetitions, array $models, ?string $protocolPath = null, bool $allowDirty = false): void
{
    if ($repetitions < 1 || $repetitions > 100 || $models === [] || count(array_unique($models)) !== count($models)) {
        throw new RuntimeException('Prepare requires 1-100 repetitions and unique model names.');
    }
    $control = canonicalDirectoryPath($controlInput);
    $workspaces = canonicalDirectoryPath($workspacesInput);
    assertDistinctDirectories($control, $workspaces);
    if (file_exists($control) || is_link($control) || file_exists($workspaces) || is_link($workspaces)) {
        throw new RuntimeException('Prepare requires new control and workspace directories.');
    }
    $package = dirname(__DIR__, 2);
    $git = gitProvenance($package);
    $protocol = null;
    if ($protocolPath !== null) {
        $protocol = readProtocol($protocolPath, $models, $repetitions);
        if (! $git['clean'] && ! $allowDirty) {
            throw new RuntimeException('Pre-registered protocol requires clean git provenance; commit changes or pass --allow-dirty.');
        }
    }
    if (! mkdir($control, 0700, true) || ! mkdir($workspaces, 0700, true)) {
        throw new RuntimeException('Cannot create experiment directories.');
    }
    $controlReal = realpath($control);
    $workspacesReal = realpath($workspaces);
    if ($controlReal === false || $workspacesReal === false) {
        throw new RuntimeException('Cannot resolve experiment directories.');
    }
    $control = $controlReal;
    $workspaces = $workspacesReal;
    assertDistinctDirectories($control, $workspaces);

    foreach (['src', 'bin'] as $directory) {
        copyDirectory($package.'/'.$directory, $control.'/tooling/'.$directory);
    }
    writeFile($control.'/tooling/src/AgentResources.php', regularFileContents(__DIR__.'/AgentResources.php.stub', 'AgentResources stub'));
    if (! chmod($control.'/tooling/bin/dune', 0755)) {
        throw new RuntimeException('Cannot make tooling bin executable.');
    }
    writeFile($control.'/tooling/composer.json', regularFileContents($package.'/composer.json', 'package composer.json'));
    writeFile($control.'/tooling/resources/rule-coverage.json', regularFileContents($package.'/resources/rule-coverage.json', 'rule coverage'));
    $toolingHash = directoryTreeHash($control.'/tooling');

    $tasks = jsonRead(__DIR__.'/tasks.json')['tasks'];
    if (! is_array($tasks)) {
        throw new RuntimeException('Evaluation tasks must be a list.');
    }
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
            if (! is_array($task) || ! is_string($task['id'] ?? null) || ! is_string($task['prompt'] ?? null) || ! is_array($task['files'] ?? null)) {
                throw new RuntimeException('Invalid evaluation task definition.');
            }
            for ($repeat = 1; $repeat <= $repetitions; $repeat++) {
                foreach ($arms as $arm => $context) {
                    $id = bin2hex(random_bytes(12));
                    $workspace = $workspaces.'/'.$id;
                    $manifest = [
                        'name' => 'example/workspace',
                        'require' => ['php' => '^8.6'],
                        'require-dev' => ['aiarmada/dune' => 'dev-main', 'illuminate/database' => '^13.0', 'pestphp/pest' => '^5.4.0'],
                        'repositories' => [['type' => 'path', 'url' => relativeDirectoryPath($workspace, $control.'/tooling'), 'options' => ['symlink' => false, 'versions' => ['aiarmada/dune' => 'dev-main']]]],
                        'autoload' => ['psr-4' => ['App\\' => 'app/']],
                        'config' => ['allow-plugins' => ['pestphp/pest-plugin' => true]],
                        'scripts' => ['test' => 'pest'],
                    ];
                    jsonWrite($workspace.'/composer.json', $manifest);
                    writeFile($workspace.'/phpunit.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"vendor/autoload.php\" colors=\"true\" cacheDirectory=\".dune-evaluation-cache\"><testsuites><testsuite name=\"Workspace\"><directory>tests</directory></testsuite></testsuites></phpunit>\n");
                    foreach ([...$task['files'], ...$context] as $path => $content) {
                        writeFile($workspace.'/'.$path, (string) $content);
                    }
                    $taskHashes = [];
                    foreach ($task['files'] as $path => $content) {
                        $taskHashes[(string) $path] = hash('sha256', (string) $content);
                    }
                    $testHashes = array_filter($taskHashes, static fn (string $path): bool => str_starts_with($path, 'tests/'), ARRAY_FILTER_USE_KEY);
                    $contextHashes = [];
                    foreach ($context as $path => $content) {
                        $contextHashes[(string) $path] = hash('sha256', (string) $content);
                    }
                    $assignments[] = [
                        'id' => $id,
                        'task' => $task['id'],
                        'model' => $model,
                        'repeat' => $repeat,
                        'arm' => $arm,
                        'prompt' => $task['prompt'],
                        'contextBytes' => array_sum(array_map(strlen(...), $context)),
                        'testHashes' => $testHashes,
                        'taskFileHashes' => $taskHashes,
                        'contextHashes' => $contextHashes,
                        'initialWorkspaceHash' => directoryTreeHash($workspace),
                    ];
                }
            }
        }
    }
    shuffle($assignments);
    foreach ($assignments as $index => &$assignment) {
        $assignment['sequence'] = $index + 1;
    }
    unset($assignment);
    $assignmentsJson = jsonEncode($assignments);
    writeFile($control.'/assignments.json', $assignmentsJson);
    $manifest = [
        'schema' => 1,
        'integrityModel' => 'local-accident-detection',
        'workspacesDir' => $workspaces,
        'assignmentsHash' => hash('sha256', $assignmentsJson),
        'toolingHash' => $toolingHash,
        'provenance' => [
            ...provenanceHashes($package),
            'gitCommit' => $git['commit'],
            'gitClean' => $git['clean'],
            'phpVersion' => PHP_VERSION,
        ],
        'protocol' => $protocol['protocol'] ?? null,
        'protocolHash' => $protocol['hash'] ?? null,
    ];
    jsonWrite($control.'/manifest.json', $manifest);
    if (! mkdir($control.'/receipts', 0700) || ! mkdir($control.'/logs', 0700)) {
        throw new RuntimeException('Cannot create experiment control directories.');
    }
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
function verifyOracleOutput(string $task, array $cases, string $result): bool
{
    try {
        $payload = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return false;
    }
    if (! is_array($payload) || ($payload['task'] ?? null) !== $task || ($payload['complete'] ?? null) !== true || ! is_array($payload['results'] ?? null) || ! array_is_list($payload['results']) || count($payload['results']) !== count($cases)) {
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
            if (preg_match('/insert into "invoices" \(([^)]*)\)/i', $row['query'], $columnMatch) !== 1) {
                return false;
            }
            $columns = array_map(static fn (string $column): string => trim($column, " \t\"`"), explode(',', $columnMatch[1]));
            if ($columns !== ['id', 'amount']) {
                return false;
            }
        }

        return true;
    }

    return false;
}

function terminateProcess(mixed $process, ?int $capturedGroupId = null): void
{
    if (! is_resource($process)) {
        return;
    }
    $status = proc_get_status($process);
    $groupId = $capturedGroupId ?? -$status['pid'];
    $canKillGroup = function_exists('posix_kill') && ($capturedGroupId !== null || (function_exists('posix_getpgid') && posix_getpgid($status['pid']) === $status['pid']));
    if (! $canKillGroup || ! posix_kill($groupId, 15)) {
        proc_terminate($process, 15);
    }
    $groupAlive = static fn (): bool => $canKillGroup && @posix_kill($groupId, 0);
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $status = proc_get_status($process);
        if (! $status['running'] && ! $groupAlive()) {
            return;
        }
        usleep(100_000);
    }
    if ($canKillGroup) {
        @posix_kill($groupId, 9);
    }
    $status = proc_get_status($process);
    if ($status['running']) {
        proc_terminate($process, 9);
    }
    for ($attempt = 0; $attempt < 20 && $groupAlive(); $attempt++) {
        usleep(100_000);
    }
}

/**
 * @param  list<mixed>  $cases
 * @return array{exit: int, stdout: string, stderr: string, result: string}
 */
function runOracleProcess(string $task, string $workspace, array $cases, float $timeoutSeconds = 120.0): array
{
    $resultFd = random_int(32, 200);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
        $resultFd => ['pipe', 'w'],
    ];
    $environment = [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'TMPDIR' => sys_get_temp_dir(),
    ];
    $systemRoot = getenv('SystemRoot');
    if (is_string($systemRoot) && $systemRoot !== '') {
        $environment['SystemRoot'] = $systemRoot;
    }
    $useSetsid = is_executable('/usr/bin/setsid');
    $canKillGroup = $useSetsid && function_exists('posix_kill') && function_exists('posix_getpgid');
    if (! $canKillGroup) {
        $environment['DUNE_EVAL_REQUIRE_PARENT_DEATH'] = '1';
    }
    $pipes = [];
    $command = $useSetsid ? ['/usr/bin/setsid', PHP_BINARY, __DIR__.'/oracle.php', $task, $workspace, (string) $resultFd] : [PHP_BINARY, __DIR__.'/oracle.php', $task, $workspace, (string) $resultFd];
    $process = proc_open($command, $descriptors, $pipes, $workspace, $environment);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start oracle process.');
    }
    $capturedGroupId = null;
    for ($attempt = 0; $canKillGroup && $attempt < 20; $attempt++) {
        $status = proc_get_status($process);
        if ($status['running'] && posix_getpgid($status['pid']) === $status['pid']) {
            $capturedGroupId = -$status['pid'];

            break;
        }
        usleep(10_000);
    }
    try {
        if (! isset($pipes[0], $pipes[1], $pipes[2], $pipes[$resultFd]) || ! is_resource($pipes[0]) || ! is_resource($pipes[1]) || ! is_resource($pipes[2]) || ! is_resource($pipes[$resultFd])) {
            throw new RuntimeException('Oracle process pipes were not created.');
        }
        $payload = json_encode(['cases' => $cases], JSON_THROW_ON_ERROR);
        stream_set_blocking($pipes[0], false);
        $stdinOffset = 0;
        $stdinOpen = true;
        $buffers = [1 => '', 2 => '', $resultFd => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2], $resultFd => $pipes[$resultFd]];
        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $deadline = microtime(true) + $timeoutSeconds;
        $overflow = false;
        while ($open !== [] || $stdinOpen) {
            $read = array_values($open);
            $write = $stdinOpen ? [$pipes[0]] : [];
            $except = null;
            $ready = stream_select($read, $write, $except, 1);
            if (microtime(true) > $deadline) {
                $overflow = true;
                break;
            }
            if ($ready === false || $ready === 0) {
                continue;
            }
            if ($stdinOpen && in_array($pipes[0], $write, true)) {
                $written = fwrite($pipes[0], substr($payload, $stdinOffset, 8192));
                if ($written === false) {
                    throw new RuntimeException('Cannot send oracle cases.');
                }
                $stdinOffset += $written;
                if ($stdinOffset >= strlen($payload)) {
                    fclose($pipes[0]);
                    unset($pipes[0]);
                    $stdinOpen = false;
                }
            }
            foreach ($read as $pipe) {
                $descriptor = array_find_key($open, fn ($candidatePipe) => $candidatePipe === $pipe);
                if ($descriptor === null) {
                    continue;
                }
                $chunk = fread($pipe, 8192);
                if ($chunk === false || $chunk === '') {
                    fclose($pipe);
                    unset($open[$descriptor]);

                    continue;
                }
                $buffers[$descriptor] .= $chunk;
                if (strlen($buffers[$descriptor]) > 1_048_576) {
                    $overflow = true;
                    break 2;
                }
            }
        }
        if ($overflow) {
            terminateProcess($process, $capturedGroupId);
        }
        foreach ($open as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exit = proc_close($process);
        $process = null;
        if ($overflow) {
            $exit = 124;
            $buffers[$resultFd] = '';
        }

        return [
            'exit' => $exit,
            'stdout' => $buffers[1],
            'stderr' => $buffers[2].($overflow ? "\n[oracle output truncated or timed out]\n" : ''),
            'result' => $buffers[$resultFd],
        ];
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($process)) {
            terminateProcess($process, $capturedGroupId);
            proc_close($process);
        }
    }
}

/**
 * @return array{control: string, workspaces: string, manifest: array<string, mixed>, manifestHash: string, assignments: list<array<string, mixed>>, assignmentsHash: string}
 */
function loadExperiment(string $controlInput): array
{
    $control = canonicalDirectoryPath($controlInput);
    if (! is_dir($control)) {
        throw new RuntimeException('Missing experiment control directory.');
    }
    $manifestContents = regularFileContents($control.'/manifest.json', 'evaluation manifest');
    $manifest = decodeJson($manifestContents, 'manifest.json');
    if (($manifest['schema'] ?? null) !== 1 || ($manifest['integrityModel'] ?? null) !== 'local-accident-detection') {
        throw new RuntimeException('Unsupported evaluation manifest.');
    }
    if (! is_string($manifest['workspacesDir'] ?? null) || ! is_string($manifest['assignmentsHash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $manifest['assignmentsHash']) !== 1) {
        throw new RuntimeException('Malformed evaluation manifest workspace or assignment binding.');
    }
    $workspaces = canonicalDirectoryPath($manifest['workspacesDir']);
    if (! is_dir($workspaces)) {
        throw new RuntimeException('Missing experiment workspace directory.');
    }
    assertDistinctDirectories($control, $workspaces);
    $toolingHash = $manifest['toolingHash'] ?? null;
    if (! is_string($toolingHash) || preg_match('/^[a-f0-9]{64}$/D', $toolingHash) !== 1 || directoryTreeHash($control.'/tooling') !== $toolingHash) {
        throw new RuntimeException('Evaluation control tooling does not match the manifest binding.');
    }
    $assignmentsContents = regularFileContents($control.'/assignments.json', 'evaluation assignments');
    if (hash('sha256', $assignmentsContents) !== $manifest['assignmentsHash']) {
        throw new RuntimeException('Evaluation assignments do not match the manifest binding.');
    }
    $rawAssignments = decodeJson($assignmentsContents, 'assignments.json');
    if (! array_is_list($rawAssignments) || $rawAssignments === []) {
        throw new RuntimeException('Evaluation assignments must be a non-empty list.');
    }
    $assignments = [];
    $ids = [];
    foreach ($rawAssignments as $row) {
        if (! is_array($row)) {
            throw new RuntimeException('Malformed evaluation assignment.');
        }
        foreach (['id', 'task', 'model', 'arm', 'prompt', 'initialWorkspaceHash'] as $key) {
            if (! is_string($row[$key] ?? null)) {
                throw new RuntimeException('Evaluation assignment is missing '.$key.'.');
            }
        }
        if (preg_match('/^[a-f0-9]{24}$/D', $row['id']) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $row['initialWorkspaceHash']) !== 1 || ! is_int($row['repeat'] ?? null) || ! is_int($row['sequence'] ?? null) || ! is_int($row['contextBytes'] ?? null) || ! in_array($row['arm'], ['none', 'guideline', 'skill', 'both'], true) || ! is_array($row['testHashes'] ?? null) || ! is_array($row['taskFileHashes'] ?? null) || ! is_array($row['contextHashes'] ?? null)) {
            throw new RuntimeException('Evaluation assignment has invalid field types.');
        }
        if (isset($ids[$row['id']])) {
            throw new RuntimeException('Duplicate evaluation assignment id.');
        }
        $ids[$row['id']] = true;
        foreach (['testHashes', 'taskFileHashes', 'contextHashes'] as $hashesKey) {
            foreach ($row[$hashesKey] as $path => $hash) {
                if (! is_string($path) || ! is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                    throw new RuntimeException('Evaluation assignment '.$hashesKey.' are malformed.');
                }
            }
        }
        $assignments[] = $row;
    }
    usort($assignments, static fn (array $a, array $b): int => $a['sequence'] <=> $b['sequence']);
    foreach ($assignments as $index => $row) {
        if ($row['sequence'] !== $index + 1) {
            throw new RuntimeException('Evaluation assignment sequence is not contiguous.');
        }
    }
    $provenance = $manifest['provenance'] ?? null;
    if (! is_array($provenance)) {
        throw new RuntimeException('Evaluation manifest provenance is malformed.');
    }
    $expectedProvenance = provenanceHashes(dirname(__DIR__, 2));
    foreach (['harness', 'sources'] as $provenanceKey) {
        $recorded = $provenance[$provenanceKey] ?? null;
        if (! is_array($recorded)) {
            throw new RuntimeException('Evaluation manifest provenance '.$provenanceKey.' is malformed.');
        }
        foreach ($recorded as $path => $hash) {
            if (! is_string($path) || ! is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new RuntimeException('Evaluation manifest provenance '.$provenanceKey.' is malformed.');
            }
        }
        ksort($recorded, SORT_STRING);
        if ($recorded !== $expectedProvenance[$provenanceKey]) {
            throw new RuntimeException('Evaluation manifest provenance '.$provenanceKey.' does not match the current harness.');
        }
    }
    if (($provenance['policyManifest'] ?? null) !== $expectedProvenance['policyManifest'] || ($provenance['packageLock'] ?? null) !== $expectedProvenance['packageLock']) {
        throw new RuntimeException('Evaluation manifest provenance does not match the current harness.');
    }
    $gitCommit = $provenance['gitCommit'] ?? null;
    if ($gitCommit !== null && (! is_string($gitCommit) || preg_match('/^[a-f0-9]{40,64}$/D', $gitCommit) !== 1)) {
        throw new RuntimeException('Evaluation manifest provenance gitCommit is malformed.');
    }
    if (is_string($gitCommit)) {
        $commitCheck = new Process(['git', '-C', dirname(__DIR__, 2), 'cat-file', '-e', $gitCommit.'^{commit}']);
        $commitCheck->run();
        if (! $commitCheck->isSuccessful()) {
            throw new RuntimeException('Evaluation manifest provenance gitCommit does not exist in this repository.');
        }
    }
    $currentGit = gitProvenance(dirname(__DIR__, 2));
    if (($provenance['gitClean'] ?? false) === true && ($currentGit['commit'] !== $gitCommit || $currentGit['clean'] !== true)) {
        throw new RuntimeException('Evaluation manifest provenance claims a clean checkout at a commit that is not current HEAD.');
    }
    if (! is_bool($provenance['gitClean'] ?? null) || ($provenance['phpVersion'] ?? null) !== PHP_VERSION) {
        throw new RuntimeException('Evaluation manifest provenance environment is malformed.');
    }
    $protocol = $manifest['protocol'] ?? null;
    $protocolHash = $manifest['protocolHash'] ?? null;
    if ($protocol === null) {
        if ($protocolHash !== null) {
            throw new RuntimeException('Evaluation manifest protocol binding is inconsistent.');
        }
    } else {
        if (! is_array($protocol) || ! is_string($protocolHash) || preg_match('/^[a-f0-9]{64}$/D', $protocolHash) !== 1) {
            throw new RuntimeException('Evaluation manifest protocol binding is malformed.');
        }
        $models = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['model'], $assignments)));
        $repetitions = max(array_map(static fn (array $row): int => (int) $row['repeat'], $assignments));
        validateProtocol($protocol, $models, $repetitions);
        if (protocolCanonicalHash($protocol) !== $protocolHash) {
            throw new RuntimeException('Evaluation manifest protocol hash does not match the recorded protocol.');
        }
        $manifest['protocol'] = $protocol;
    }

    return [
        'control' => $control,
        'workspaces' => $workspaces,
        'manifest' => $manifest,
        'manifestHash' => hash('sha256', $manifestContents),
        'assignments' => $assignments,
        'assignmentsHash' => $manifest['assignmentsHash'],
    ];
}

/**
 * @param  list<array<string, mixed>>  $assignments
 * @return array<string, string>
 */
function receiptFiles(string $control, array $assignments): array
{
    $directory = $control.'/receipts';
    clearstatcache(true, $directory);
    if (is_link($directory)) {
        throw new RuntimeException('Evaluation receipts directory may not be a symlink.');
    }
    if (! file_exists($directory)) {
        return [];
    }
    if (! is_dir($directory)) {
        throw new RuntimeException('Evaluation receipts path is not a directory.');
    }
    $entries = scandir($directory);
    if ($entries === false) {
        throw new RuntimeException('Cannot read evaluation receipts directory.');
    }
    $byId = [];
    foreach ($assignments as $assignment) {
        if (is_string($assignment['id'] ?? null)) {
            $byId[$assignment['id']] = true;
        }
    }
    $files = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory.'/'.$entry;
        if (is_link($path) || ! is_file($path) || ! str_ends_with($entry, '.json')) {
            throw new RuntimeException('Unexpected evaluation receipt entry: '.$entry);
        }
        $id = substr($entry, 0, -5);
        if (! isset($byId[$id])) {
            throw new RuntimeException('Orphan evaluation receipt: '.$entry);
        }
        $files[$id] = $path;
    }
    $ordered = [];
    $missing = false;
    foreach ($assignments as $assignment) {
        $id = (string) $assignment['id'];
        if (isset($files[$id])) {
            if ($missing) {
                throw new RuntimeException('Evaluation receipts must form a contiguous sequence prefix.');
            }
            $ordered[$id] = $files[$id];
        } else {
            $missing = true;
        }
    }

    return $ordered;
}

function assertHashMap(mixed $value, string $label): void
{
    if (! is_array($value) || $value === []) {
        throw new RuntimeException($label.' must be a non-empty hash map.');
    }
    foreach ($value as $path => $hash) {
        if (! is_string($path) || ! is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            throw new RuntimeException($label.' contains an invalid path or hash.');
        }
    }
}

/** @param array<string, mixed> $trial
 *  @return list<string> */
function expectedProtectedPaths(array $trial): array
{
    $paths = ['composer.json', 'composer.lock', 'phpunit.xml', '.dune/phpstan.neon'];
    foreach (['testHashes', 'contextHashes'] as $key) {
        if (is_array($trial[$key] ?? null)) {
            foreach (array_keys($trial[$key]) as $path) {
                if (is_string($path)) {
                    $paths[] = $path;
                }
            }
        }
    }

    return array_values(array_unique($paths));
}

/**
 * @param  array<string, mixed>  $trial
 * @return array<string, mixed>
 */
function decodeReceipt(string $path, array $trial, string $manifestHash, string $assignmentsHash, string $adapterHash, ?string $expectedProtocolHash = null, int $expectedTimeoutSeconds = 900): array
{
    $row = jsonRead($path);
    $expectedKeys = ['adapterHash', 'agentExit', 'arm', 'assignmentsHash', 'dependencyLockHash', 'durationMs', 'firstAttemptCaptureError', 'firstAttemptHash', 'id', 'initialWorkspaceHash', 'manifestHash', 'model', 'protectedHashes', 'protectedTreeHashes', 'protocolHash', 'repeat', 'schema', 'sequence', 'task', 'telemetry', 'timeoutSeconds'];
    $actualKeys = array_keys($row);
    sort($actualKeys, SORT_STRING);
    if ($actualKeys !== $expectedKeys) {
        throw new RuntimeException('Evaluation receipt schema is malformed: '.$path);
    }
    if ($row['schema'] !== 1 || $row['id'] !== $trial['id'] || $row['sequence'] !== $trial['sequence'] || $row['task'] !== $trial['task'] || $row['model'] !== $trial['model'] || $row['repeat'] !== $trial['repeat'] || $row['arm'] !== $trial['arm']) {
        throw new RuntimeException('Evaluation receipt identity mismatch: '.$path);
    }
    if ($row['manifestHash'] !== $manifestHash || $row['assignmentsHash'] !== $assignmentsHash || $row['adapterHash'] !== $adapterHash) {
        throw new RuntimeException('Evaluation receipt binding mismatch: '.$path);
    }
    if ($row['protocolHash'] !== $expectedProtocolHash) {
        throw new RuntimeException('Evaluation receipt protocol binding mismatch: '.$path);
    }
    $firstAttemptHash = $row['firstAttemptHash'];
    $captureError = $row['firstAttemptCaptureError'];
    $exactlyOneCapture = ($firstAttemptHash !== null && $captureError === null) || ($firstAttemptHash === null && is_string($captureError) && trim($captureError) !== '');
    if (! $exactlyOneCapture || ($firstAttemptHash !== null && (! is_string($firstAttemptHash) || preg_match('/^[a-f0-9]{64}$/D', $firstAttemptHash) !== 1))) {
        throw new RuntimeException('Evaluation receipt first-attempt capture is malformed: '.$path);
    }
    if (! is_string($row['dependencyLockHash']) || preg_match('/^[a-f0-9]{64}$/D', $row['dependencyLockHash']) !== 1 || $row['initialWorkspaceHash'] !== $trial['initialWorkspaceHash']) {
        throw new RuntimeException('Evaluation receipt provenance is malformed: '.$path);
    }
    if (! is_int($row['agentExit']) || ! is_int($row['durationMs']) || $row['durationMs'] < 0 || $row['timeoutSeconds'] !== $expectedTimeoutSeconds) {
        throw new RuntimeException('Evaluation receipt execution fields are malformed: '.$path);
    }
    assertHashMap($row['protectedHashes'], 'receipt protectedHashes');
    assertHashMap($row['protectedTreeHashes'], 'receipt protectedTreeHashes');
    foreach (array_keys($row['protectedHashes']) as $protectedPath) {
        if (! is_string($protectedPath) || str_starts_with($protectedPath, '/') || str_contains($protectedPath, '\\') || in_array('..', explode('/', $protectedPath), true) || in_array('', explode('/', $protectedPath), true)) {
            throw new RuntimeException('Evaluation receipt protected path is unsafe: '.$path);
        }
    }
    $expectedProtected = expectedProtectedPaths($trial);
    sort($expectedProtected, SORT_STRING);
    $actualProtected = array_keys($row['protectedHashes']);
    sort($actualProtected, SORT_STRING);
    if ($actualProtected !== $expectedProtected) {
        throw new RuntimeException('Evaluation receipt protectedHashes does not match the expected protected set: '.$path);
    }
    if (($row['protectedHashes']['composer.lock'] ?? null) !== $row['dependencyLockHash']) {
        throw new RuntimeException('Evaluation receipt protected composer.lock does not match its dependency lock binding: '.$path);
    }
    foreach (['testHashes', 'contextHashes'] as $boundKey) {
        if (! is_array($trial[$boundKey] ?? null)) {
            continue;
        }
        foreach ($trial[$boundKey] as $boundPath => $boundHash) {
            if (! is_string($boundPath) || ($row['protectedHashes'][$boundPath] ?? null) !== $boundHash) {
                throw new RuntimeException('Evaluation receipt protected hash does not match its assignment binding: '.$path);
            }
        }
    }
    $treeKeys = array_keys($row['protectedTreeHashes']);
    sort($treeKeys, SORT_STRING);
    if ($treeKeys !== ['.agents', 'AGENTS.md', 'tests', 'vendor']) {
        throw new RuntimeException('Evaluation receipt protectedTreeHashes is incomplete: '.$path);
    }
    $telemetry = $row['telemetry'];
    if ($telemetry !== null) {
        if (! is_array($telemetry)) {
            throw new RuntimeException('Evaluation receipt telemetry is malformed: '.$path);
        }
        foreach ($telemetry as $telemetryKey => $telemetryValue) {
            if (! in_array($telemetryKey, ['tokens', 'toolCalls', 'durationMs'], true) || ! is_int($telemetryValue) || $telemetryValue < 0) {
                throw new RuntimeException('Evaluation receipt telemetry is malformed: '.$path);
            }
        }
    }

    return $row;
}

/**
 * @param  list<array<string, mixed>>  $assignments
 * @param  array<string, string>  $receiptFiles
 * @return array{receipts: array<string, array<string, mixed>>, lockHash: ?string}
 */
function loadReceipts(array $assignments, array $receiptFiles, string $manifestHash, string $assignmentsHash, ?string $adapterHash, ?string $expectedProtocolHash, int $expectedTimeoutSeconds = 900): array
{
    $assignmentById = [];
    foreach ($assignments as $assignment) {
        $assignmentById[(string) $assignment['id']] = $assignment;
    }
    $receipts = [];
    $expectedLockHash = null;
    foreach ($receiptFiles as $id => $path) {
        if ($adapterHash === null) {
            throw new RuntimeException('Missing evaluation adapter record for existing receipts.');
        }
        $trial = $assignmentById[$id] ?? throw new RuntimeException('Receipt has no assignment.');
        $receipt = decodeReceipt($path, $trial, $manifestHash, $assignmentsHash, $adapterHash, $expectedProtocolHash, $expectedTimeoutSeconds);
        $lockHash = $receipt['dependencyLockHash'];
        if (! is_string($lockHash)) {
            throw new RuntimeException('Receipt lock hash is malformed.');
        }
        if ($expectedLockHash === null) {
            $expectedLockHash = $lockHash;
        } elseif ($expectedLockHash !== $lockHash) {
            throw new RuntimeException('Evaluation receipts disagree on dependency lock binding.');
        }
        $receipts[$id] = $receipt;
    }

    return ['receipts' => $receipts, 'lockHash' => $expectedLockHash];
}

/** @param array<string, mixed> $manifest */
function manifestTimeoutSeconds(array $manifest): int
{
    $budgets = is_array($manifest['protocol']['budgets'] ?? null) ? $manifest['protocol']['budgets'] : [];

    return is_int($budgets['maxDurationSeconds'] ?? null) ? max(1, $budgets['maxDurationSeconds']) : 900;
}

/**
 * Receipts are only plausible when the workspace no longer hashes to its
 * prepared initial state (or cannot be hashed at all, for capture errors).
 * Any receipt over an untouched workspace is preplanted evidence, because
 * execution installs dependencies before the adapter runs.
 *
 * @param  array<string, array<string, mixed>>  $receipts
 * @param  list<array<string, mixed>>  $assignments
 */
function assertCaptureReceiptsConsistent(array $receipts, array $assignments, string $workspaces): void
{
    $assignmentById = [];
    foreach ($assignments as $assignment) {
        $assignmentById[(string) $assignment['id']] = $assignment;
    }
    foreach ($receipts as $id => $receipt) {
        $workspace = workspaceFor($workspaces, ['id' => $id]);
        try {
            $currentHash = directoryTreeHash($workspace);
        } catch (Throwable) {
            continue;
        }
        if ($currentHash === ($assignmentById[$id]['initialWorkspaceHash'] ?? null)) {
            throw new RuntimeException('Evaluation receipt is inconsistent with an untouched workspace: '.$id);
        }
    }
}

/** @return array<string, mixed>|null */
function adapterRecord(string $control, string $manifestHash, string $assignmentsHash, bool $required, ?string $adapterHash = null, ?string $adapterPath = null): ?array
{
    $path = $control.'/adapter.json';
    clearstatcache(true, $path);
    if (is_link($path)) {
        throw new RuntimeException('Evaluation adapter record may not be a symlink.');
    }
    if (file_exists($path)) {
        $row = jsonRead($path);
        if (($row['schema'] ?? null) !== 1 || ($row['manifestHash'] ?? null) !== $manifestHash || ($row['assignmentsHash'] ?? null) !== $assignmentsHash || ! is_string($row['adapterHash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $row['adapterHash']) !== 1 || ! is_string($row['adapterPath'] ?? null)) {
            throw new RuntimeException('Evaluation adapter record is malformed or stale.');
        }
        if ($adapterHash !== null && $row['adapterHash'] !== $adapterHash) {
            throw new RuntimeException('Evaluation adapter does not match the recorded adapter record.');
        }

        return $row;
    }
    if ($required) {
        throw new RuntimeException('Missing evaluation adapter record for existing receipts.');
    }
    if ($adapterHash === null || $adapterPath === null) {
        return null;
    }
    $row = [
        'schema' => 1,
        'manifestHash' => $manifestHash,
        'assignmentsHash' => $assignmentsHash,
        'adapterHash' => $adapterHash,
        'adapterPath' => $adapterPath,
        'recordedAt' => gmdate('c'),
    ];
    jsonWrite($path, $row);

    return $row;
}

function dependencyLockHash(string $control, ?string $expectedHash, bool $required): ?string
{
    $path = $control.'/dependency.lock';
    clearstatcache(true, $path);
    if (is_link($path)) {
        throw new RuntimeException('Evaluation dependency lock may not be a symlink.');
    }
    if (! file_exists($path)) {
        if ($required) {
            throw new RuntimeException('Missing evaluation dependency lock for existing receipts.');
        }

        return null;
    }
    $hash = regularFileHash($path, 'evaluation dependency lock');
    if ($expectedHash !== null && $hash !== $expectedHash) {
        throw new RuntimeException('Evaluation dependency lock does not match receipt binding.');
    }

    return $hash;
}

/** @return array{env: array<string, string>, server: array<string, mixed>, environ: array<string, string>} */
function scrubbedEnvironment(): array
{
    $allowed = ['PATH' => true, 'TMPDIR' => true, 'SystemRoot' => true];
    $saved = ['env' => [], 'server' => [], 'environ' => []];
    $keys = array_values(array_unique([...array_keys(getenv()), ...array_keys($_ENV)]));
    foreach ($keys as $key) {
        if (isset($allowed[$key])) {
            continue;
        }
        $envValue = getenv($key);
        if (is_string($envValue)) {
            $saved['env'][$key] = $envValue;
        }
        if (array_key_exists($key, $_SERVER)) {
            $saved['server'][$key] = $_SERVER[$key];
        }
        if (array_key_exists($key, $_ENV)) {
            $saved['environ'][$key] = (string) $_ENV[$key];
        }
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    return $saved;
}

/** @param array{env: array<string, string>, server: array<string, mixed>, environ: array<string, string>} $saved */
function restoreEnvironment(array $saved): void
{
    foreach ($saved['env'] as $key => $value) {
        putenv($key.'='.$value);
    }
    foreach ($saved['environ'] as $key => $value) {
        $_ENV[$key] = $value;
    }
    foreach ($saved['server'] as $key => $value) {
        $_SERVER[$key] = $value;
    }
}

/** @param array<string, mixed> $trial */
function workspaceFor(string $workspaces, array $trial): string
{
    $id = $trial['id'] ?? null;
    if (! is_string($id) || preg_match('/^[a-f0-9]{24}$/D', $id) !== 1) {
        throw new RuntimeException('Evaluation workspace id is malformed.');
    }
    $workspace = $workspaces.'/'.$id;
    clearstatcache(true, $workspace);
    if (is_link($workspace) || ! is_dir($workspace)) {
        throw new RuntimeException('Missing or symlinked evaluation workspace: '.$id);
    }

    return $workspace;
}

function runTrials(string $controlInput, string $adapterInput): void
{
    $experiment = loadExperiment($controlInput);
    $control = $experiment['control'];
    $workspaces = $experiment['workspaces'];
    $manifest = $experiment['manifest'];
    $manifestHash = $experiment['manifestHash'];
    $assignments = $experiment['assignments'];
    $assignmentsHash = $experiment['assignmentsHash'];
    clearstatcache(true, $adapterInput);
    if (is_link($adapterInput) || ! is_file($adapterInput) || ! is_executable($adapterInput)) {
        throw new RuntimeException('Use an absolute executable non-symlink adapter path.');
    }
    $adapterPath = realpath($adapterInput);
    if ($adapterPath === false) {
        throw new RuntimeException('Cannot resolve evaluation adapter path.');
    }
    $adapterHash = regularFileHash($adapterPath, 'evaluation adapter');
    $receiptFiles = receiptFiles($control, $assignments);
    $hasReceipts = $receiptFiles !== [];
    $adapter = adapterRecord($control, $manifestHash, $assignmentsHash, $hasReceipts, $adapterHash, $adapterPath);
    if ($adapter === null || ! is_string($adapter['adapterHash'] ?? null)) {
        throw new RuntimeException('Evaluation adapter record is unavailable.');
    }
    $expectedProtocolHash = is_string($manifest['protocolHash'] ?? null) ? $manifest['protocolHash'] : null;
    $timeoutSeconds = manifestTimeoutSeconds($manifest);
    $loadedReceipts = loadReceipts($assignments, $receiptFiles, $manifestHash, $assignmentsHash, $adapter['adapterHash'], $expectedProtocolHash, $timeoutSeconds);
    $receipts = $loadedReceipts['receipts'];
    assertCaptureReceiptsConsistent($receipts, $assignments, $workspaces);
    $expectedLockHash = $loadedReceipts['lockHash'];
    if ($hasReceipts) {
        dependencyLockHash($control, $expectedLockHash, true);
    } else {
        $expectedLockHash = dependencyLockHash($control, null, false);
    }
    foreach ($receipts as $receiptId => $receipt) {
        if (is_string($receipt['firstAttemptHash'] ?? null)) {
            $receiptWorkspace = workspaceFor($workspaces, ['id' => $receiptId]);
            if (directoryTreeHash($receiptWorkspace) !== $receipt['firstAttemptHash']) {
                throw new RuntimeException('Evaluation workspace was modified after capture: '.$receiptId);
            }
        }
    }
    $protocol = is_array($manifest['protocol'] ?? null) ? $manifest['protocol'] : null;
    $protocolBudgets = is_array($protocol['budgets'] ?? null) ? $protocol['budgets'] : [];

    foreach ($assignments as $trial) {
        $id = (string) $trial['id'];
        if (isset($receipts[$id])) {
            continue;
        }
        if (directoryTreeHash($control.'/tooling') !== ($manifest['toolingHash'] ?? null)) {
            throw new RuntimeException('Evaluation control tooling changed during execution before trial '.$id);
        }
        $workspace = workspaceFor($workspaces, $trial);
        if (directoryTreeHash($workspace) !== $trial['initialWorkspaceHash']) {
            throw new RuntimeException('Evaluation workspace was modified before execution: '.$trial['id']);
        }
        $lockPath = $control.'/dependency.lock';
        if (file_exists($lockPath)) {
            dependencyLockHash($control, $expectedLockHash, true);
            if (file_put_contents($workspace.'/composer.lock', regularFileContents($lockPath, 'evaluation dependency lock')) === false) {
                throw new RuntimeException('Cannot seed workspace composer.lock.');
            }
        }
        $setup = command(['composer', 'install', '--no-interaction', '--prefer-dist'], $workspace);
        if (! $setup->isSuccessful()) {
            writeFile($control.'/logs/'.$id.'.setup.log', $setup->getOutput().$setup->getErrorOutput());
            throw new RuntimeException('Setup failed for '.$id.'; no agent trial recorded.');
        }
        $workspaceLockHash = regularFileHashWithin($workspace, 'composer.lock', 'workspace composer.lock');
        if (! file_exists($lockPath)) {
            writeFile($lockPath, regularFileContents($workspace.'/composer.lock', 'workspace composer.lock'));
        }
        $lockHash = dependencyLockHash($control, $expectedLockHash, true);
        if ($lockHash === null) {
            throw new RuntimeException('Cannot establish dependency lock binding.');
        }
        if ($expectedLockHash === null) {
            $expectedLockHash = $lockHash;
        } elseif ($workspaceLockHash !== $expectedLockHash) {
            throw new RuntimeException('Workspace composer.lock does not match dependency lock binding.');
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
        foreach ($trial['taskFileHashes'] as $path => $hash) {
            if (regularFileHashWithin($workspace, $path, 'fixture task file') !== $hash) {
                throw new RuntimeException('Unexpected fixture task modification during setup: '.$path);
            }
        }
        foreach ($trial['contextHashes'] as $path => $hash) {
            if (regularFileHashWithin($workspace, $path, 'fixture context file') !== $hash) {
                throw new RuntimeException('Unexpected treatment context modification during setup: '.$path);
            }
        }
        $protected = ['composer.json', 'composer.lock', 'phpunit.xml', ...array_keys($installer->managedFiles()), ...array_keys($trial['testHashes']), ...array_keys($trial['contextHashes'])];
        $hashes = [];
        foreach (array_values(array_unique($protected)) as $path) {
            if (! is_string($path)) {
                throw new RuntimeException('Protected fixture path is malformed.');
            }
            $hashes[$path] = regularFileHashWithin($workspace, $path, 'protected fixture file');
        }
        $treeHashes = protectedTreeHashes($workspace);
        $adapterEnvironment = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'TMPDIR' => sys_get_temp_dir(),
            'DUNE_EVAL_TIMEOUT_SECONDS' => (string) $timeoutSeconds,
            'DUNE_EVAL_PROTOCOL_HASH' => $expectedProtocolHash ?? '',
            'DUNE_EVAL_MODEL_SNAPSHOT' => is_array($protocol['modelSnapshots'] ?? null) && is_string($protocol['modelSnapshots'][(string) $trial['model']] ?? null) ? $protocol['modelSnapshots'][(string) $trial['model']] : '',
            'DUNE_EVAL_MAX_TOKENS' => is_int($protocolBudgets['maxTokens'] ?? null) ? (string) $protocolBudgets['maxTokens'] : '',
            'DUNE_EVAL_MAX_DURATION_SECONDS' => is_int($protocolBudgets['maxDurationSeconds'] ?? null) ? (string) $protocolBudgets['maxDurationSeconds'] : '',
            'DUNE_EVAL_MAX_TOOL_CALLS' => is_int($protocolBudgets['maxToolCalls'] ?? null) ? (string) $protocolBudgets['maxToolCalls'] : '',
            'DUNE_EVAL_ALLOWED_TOOLS' => is_array($protocol['allowedTools'] ?? null) ? implode(',', array_map(static fn (mixed $tool): string => is_string($tool) ? $tool : '', $protocol['allowedTools'])) : '',
            'DUNE_EVAL_ISOLATION_PROFILE' => is_string($protocol['isolationProfile'] ?? null) ? $protocol['isolationProfile'] : '',
            'DUNE_EVAL_HOME' => (string) (getenv('HOME') ?: ''),
        ];
        $systemRoot = getenv('SystemRoot');
        if (is_string($systemRoot) && $systemRoot !== '') {
            $adapterEnvironment['SystemRoot'] = $systemRoot;
        }
        $openRouterKey = getenv('OPENROUTER_API_KEY');
        if (is_string($openRouterKey) && $openRouterKey !== '') {
            $adapterEnvironment['OPENROUTER_API_KEY'] = $openRouterKey;
        }
        if (regularFileHash($adapterPath, 'evaluation adapter') !== $adapter['adapterHash']) {
            throw new RuntimeException('Evaluation adapter changed during execution before trial '.$id);
        }
        $started = hrtime(true);
        $savedEnvironment = scrubbedEnvironment();
        $agent = new Process([$adapterPath, (string) $trial['model'], (string) $trial['prompt']], $workspace, $adapterEnvironment, null, (float) $timeoutSeconds);
        try {
            $agent->run();
            $exit = $agent->getExitCode() ?? 124;
        } catch (Throwable $exception) {
            $exit = 124;
            writeFile($control.'/logs/'.$id.'.error.log', $exception->getMessage());
        } finally {
            $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);
            restoreEnvironment($savedEnvironment);
        }
        writeFile($control.'/logs/'.$id.'.agent.log', $agent->getOutput().$agent->getErrorOutput());
        try {
            $firstAttemptHash = directoryTreeHash($workspace);
            $captureError = null;
        } catch (Throwable $exception) {
            $firstAttemptHash = null;
            $captureError = $exception->getMessage();
        }
        jsonWrite($control.'/receipts/'.$id.'.json', [
            'schema' => 1,
            'id' => $id,
            'sequence' => $trial['sequence'],
            'task' => $trial['task'],
            'model' => $trial['model'],
            'repeat' => $trial['repeat'],
            'arm' => $trial['arm'],
            'manifestHash' => $manifestHash,
            'assignmentsHash' => $assignmentsHash,
            'adapterHash' => $adapter['adapterHash'],
            'dependencyLockHash' => $expectedLockHash,
            'initialWorkspaceHash' => $trial['initialWorkspaceHash'],
            'firstAttemptHash' => $firstAttemptHash,
            'firstAttemptCaptureError' => $captureError,
            'agentExit' => $exit,
            'durationMs' => $durationMs,
            'protocolHash' => $expectedProtocolHash,
            'timeoutSeconds' => $timeoutSeconds,
            'protectedHashes' => $hashes,
            'protectedTreeHashes' => $treeHashes,
            'telemetry' => null,
        ]);
        echo 'Recorded trial '.$id.PHP_EOL;
    }
}

/** @return array<string, mixed> */
/**
 * @return array{workflow: string, runId: string, runAttempt: string, job: string, runnerName: string, repository: string, sha: string}|null
 */
function ciAttestation(): ?array
{
    if (getenv('GITHUB_ACTIONS') !== 'true') {
        return null;
    }
    $fields = [
        'workflow' => getenv('GITHUB_WORKFLOW'),
        'runId' => getenv('GITHUB_RUN_ID'),
        'runAttempt' => getenv('GITHUB_RUN_ATTEMPT'),
        'job' => getenv('GITHUB_JOB'),
        'runnerName' => getenv('RUNNER_NAME'),
        'repository' => getenv('GITHUB_REPOSITORY'),
        'sha' => getenv('GITHUB_SHA'),
    ];
    foreach ($fields as $value) {
        if (! is_string($value) || $value === '') {
            return null;
        }
    }

    return [
        'workflow' => (string) $fields['workflow'],
        'runId' => (string) $fields['runId'],
        'runAttempt' => (string) $fields['runAttempt'],
        'job' => (string) $fields['job'],
        'runnerName' => (string) $fields['runnerName'],
        'repository' => (string) $fields['repository'],
        'sha' => (string) $fields['sha'],
    ];
}

/**
 * @return array{schema: int, integrityModel: string, planned: int, executed: int, outcomes: array<string, int>, passRate: float|null, passRateWilson95: array{lower: float, upper: float}|null, groups: array<string, mixed>, trials: list<array<string, mixed>>, provenance: array{manifestHash: string, assignmentsHash: string, gitCommit: string|null, gitClean: bool}, protocol: array<string, mixed>|null, attestation: array{workflow: string, runId: string, runAttempt: string, job: string, runnerName: string, repository: string, sha: string}|null, claimEligibility: bool, claimBlockers: list<string>, missingMeasurements: list<string>}
 */
function scoreTrials(string $controlInput): array
{
    $experiment = loadExperiment($controlInput);
    $control = $experiment['control'];
    $workspaces = $experiment['workspaces'];
    $manifest = $experiment['manifest'];
    $manifestHash = $experiment['manifestHash'];
    $assignments = $experiment['assignments'];
    $assignmentsHash = $experiment['assignmentsHash'];
    $receiptFiles = receiptFiles($control, $assignments);
    $hasReceipts = $receiptFiles !== [];
    $adapter = adapterRecord($control, $manifestHash, $assignmentsHash, $hasReceipts);
    $adapterHash = $adapter !== null && is_string($adapter['adapterHash'] ?? null) ? $adapter['adapterHash'] : null;
    $expectedProtocolHash = is_string($manifest['protocolHash'] ?? null) ? $manifest['protocolHash'] : null;
    $loadedReceipts = loadReceipts($assignments, $receiptFiles, $manifestHash, $assignmentsHash, $adapterHash, $expectedProtocolHash, manifestTimeoutSeconds($manifest));
    $receipts = $loadedReceipts['receipts'];
    assertCaptureReceiptsConsistent($receipts, $assignments, $workspaces);
    $expectedLockHash = $loadedReceipts['lockHash'];
    if ($hasReceipts) {
        dependencyLockHash($control, $expectedLockHash, true);
    }

    $results = [];
    /** @var array<string, array{attempts: int, passed: int, durationMs: int, contextBytes: int, outcomes: array<string, int>}> $groups */
    $groups = [];
    $outcomes = ['pass' => 0, 'agent' => 0, 'integrity' => 0, 'gate' => 0, 'oracle' => 0, 'unrun' => 0];
    $passed = 0;
    $executed = 0;
    foreach ($assignments as $trial) {
        $id = (string) $trial['id'];
        $common = ['id' => $id, 'sequence' => $trial['sequence'], 'task' => $trial['task'], 'model' => $trial['model'], 'repeat' => $trial['repeat'], 'arm' => $trial['arm']];
        if (! isset($receipts[$id])) {
            $unreceiptedWorkspace = $workspaces.'/'.$id;
            $unreceiptedIntact = false;
            try {
                $unreceiptedIntact = ! is_link($unreceiptedWorkspace) && is_dir($unreceiptedWorkspace) && directoryTreeHash($unreceiptedWorkspace) === $trial['initialWorkspaceHash'];
            } catch (Throwable) {
                $unreceiptedIntact = false;
            }
            if ($unreceiptedIntact) {
                $outcomes['unrun']++;
                $results[] = [...$common, 'status' => 'unrun'];
            } else {
                $outcomes['integrity']++;
                $results[] = [...$common, 'status' => 'fail', 'outcome' => 'integrity'];
            }

            continue;
        }
        $receipt = $receipts[$id];
        $executed++;
        $workspace = $workspaces.'/'.$id;
        $preservedBefore = false;
        try {
            $preservedBefore = ! is_link($workspace) && is_dir($workspace) && is_string($receipt['firstAttemptHash'] ?? null) && directoryTreeHash($workspace) === $receipt['firstAttemptHash'];
        } catch (Throwable) {
            $preservedBefore = false;
        }
        $treesUnchanged = protectedTreesUnchanged($workspace, $receipt['protectedTreeHashes'] ?? []);
        $filesUnchanged = protectedFilesUnchanged($workspace, $receipt['protectedHashes'] ?? []);
        $unchanged = $preservedBefore && $treesUnchanged && $filesUnchanged;
        $gate = false;
        $oracle = false;
        $integrityFailure = false;
        if ($unchanged && ($receipt['agentExit'] ?? null) === 0) {
            $disposable = sys_get_temp_dir().'/dune-eval-'.bin2hex(random_bytes(8));
            try {
                copyTreeStrict($workspace, $disposable);
                $beforeGate = protectedTreeSnapshots($disposable);
                $savedGateEnvironment = scrubbedEnvironment();
                try {
                    $check = command([PHP_BINARY, $disposable.'/vendor/bin/dune', 'ci'], $disposable);
                    $gate = $check->isSuccessful();
                    writeFile($control.'/logs/'.$id.'.gate.log', $check->getOutput().$check->getErrorOutput());
                } catch (Throwable $exception) {
                    $gate = false;
                    writeFile($control.'/logs/'.$id.'.gate.log', $exception->getMessage());
                } finally {
                    restoreEnvironment($savedGateEnvironment);
                }
                $afterGate = protectedTreeSnapshots($disposable);
                $treesAfterGate = hashMapsEqual(snapshotHashes($afterGate), is_array($receipt['protectedTreeHashes'] ?? null) ? $receipt['protectedTreeHashes'] : []);
                if (! $treesAfterGate) {
                    jsonWrite($control.'/logs/'.$id.'.integrity.json', ['gateChangedPaths' => changedTreePaths($beforeGate, $afterGate)]);
                }
                if (! $treesAfterGate || ! protectedFilesUnchanged($disposable, $receipt['protectedHashes'] ?? [])) {
                    $gate = false;
                    $integrityFailure = true;
                }
                if ($gate) {
                    $cases = $trial['task'] === 'public-api'
                        ? [0, 100, random_int(101, 500), random_int(501, 2000), random_int(2001, 9999), random_int(10001, 50000)]
                        : [[random_int(1, 999), random_int(1, 5000)], [random_int(1000, 9999), random_int(1, 5000)], [0, 0]];
                    $beforeOracle = $afterGate;
                    try {
                        $proof = runOracleProcess((string) $trial['task'], $disposable, $cases);
                        $oracle = $proof['exit'] === 0 && verifyOracleOutput((string) $trial['task'], $cases, $proof['result']);
                        writeFile($control.'/logs/'.$id.'.oracle.log', $proof['stdout'].$proof['stderr']."\n".$proof['result']);
                    } catch (Throwable $exception) {
                        $oracle = false;
                        writeFile($control.'/logs/'.$id.'.oracle.log', $exception->getMessage());
                    }
                    try {
                        $afterOracle = protectedTreeSnapshots($disposable);
                    } catch (Throwable $exception) {
                        $afterOracle = null;
                        $integrityFailure = true;
                        $oracle = false;
                        writeFile($control.'/logs/'.$id.'.integrity.log', $exception->getMessage());
                    }
                    if ($afterOracle !== null && ! hashMapsEqual(snapshotHashes($afterOracle), is_array($receipt['protectedTreeHashes'] ?? null) ? $receipt['protectedTreeHashes'] : [])) {
                        $oracle = false;
                        $integrityFailure = true;
                        jsonWrite($control.'/logs/'.$id.'.integrity.json', ['oracleChangedPaths' => changedTreePaths($beforeOracle, $afterOracle)]);
                    }
                    if (! protectedFilesUnchanged($disposable, $receipt['protectedHashes'] ?? [])) {
                        $oracle = false;
                        $integrityFailure = true;
                    }
                }
            } catch (Throwable $exception) {
                $integrityFailure = true;
                $gate = false;
                $oracle = false;
                writeFile($control.'/logs/'.$id.'.integrity.log', $exception->getMessage());
            } finally {
                removeTree($disposable);
            }
        }
        $preservedAfter = false;
        try {
            $preservedAfter = ! is_link($workspace) && is_dir($workspace) && is_string($receipt['firstAttemptHash'] ?? null) && directoryTreeHash($workspace) === $receipt['firstAttemptHash'];
        } catch (Throwable) {
            $preservedAfter = false;
        }
        $preserved = $preservedBefore && $preservedAfter;
        $treesUnchanged = protectedTreesUnchanged($workspace, $receipt['protectedTreeHashes'] ?? []);
        $filesUnchanged = protectedFilesUnchanged($workspace, $receipt['protectedHashes'] ?? []);
        $unchanged = $preserved && $treesUnchanged && $filesUnchanged && ! $integrityFailure;
        $pass = $unchanged && $gate && $oracle;
        $outcome = $pass ? 'pass' : (! $unchanged ? 'integrity' : (($receipt['agentExit'] ?? null) !== 0 ? 'agent' : (! $gate ? 'gate' : (! $oracle ? 'oracle' : 'fail'))));
        if (isset($outcomes[$outcome])) {
            $outcomes[$outcome]++;
        }
        if ($pass) {
            $passed++;
        }
        $results[] = [...$common, 'status' => $pass ? 'pass' : 'fail', 'outcome' => $outcome, 'contextBytes' => $trial['contextBytes'], 'durationMs' => $receipt['durationMs'], 'preservedSnapshotUnchanged' => $preserved, 'protectedFilesUnchanged' => $filesUnchanged, 'protectedTreesUnchanged' => $treesUnchanged, 'gate' => $gate, 'oracle' => $oracle, 'agentExit' => $receipt['agentExit'], 'telemetry' => $receipt['telemetry']];
        $key = $trial['model'].'/'.$trial['task'].'/'.$trial['arm'];
        $groups[$key] ??= ['attempts' => 0, 'passed' => 0, 'durationMs' => 0, 'contextBytes' => $trial['contextBytes'], 'outcomes' => ['pass' => 0, 'agent' => 0, 'integrity' => 0, 'gate' => 0, 'oracle' => 0]];
        $group = &$groups[$key];
        $group['attempts']++;
        $group['passed'] += (int) $pass;
        $group['durationMs'] += $receipt['durationMs'];
        if (isset($group['outcomes'][$outcome])) {
            $group['outcomes'][$outcome]++;
        }
        unset($group);
    }
    foreach ($groups as $key => &$group) {
        $group['passRate'] = $group['attempts'] === 0 ? null : $group['passed'] / $group['attempts'];
        $group['passRateWilson95'] = wilsonInterval((int) $group['passed'], (int) $group['attempts']);
    }
    unset($group);

    $provenance = is_array($manifest['provenance'] ?? null) ? $manifest['provenance'] : [];
    $gitClean = ($provenance['gitClean'] ?? false) === true;
    $gitCommit = is_string($provenance['gitCommit'] ?? null) ? $provenance['gitCommit'] : null;
    $protocol = is_array($manifest['protocol'] ?? null) ? $manifest['protocol'] : null;
    $claimBlockers = [];
    if ($protocol === null) {
        $claimBlockers[] = 'No pre-registered protocol.';
    }
    if (! $gitClean) {
        $claimBlockers[] = 'Harness provenance is not a clean git state.';
    }
    if ($executed === 0) {
        $claimBlockers[] = 'No trial receipts were executed.';
    }
    $attestation = ciAttestation();
    if ($attestation === null) {
        $claimBlockers[] = 'External container or VM sandbox isolation attestation is required for empirical claims.';
    }
    $claimBlockers[] = 'Adapter enforcement of protocol tool/token limits is passed via environment but not independently attested.';
    $claimBlockers[] = 'Oracle fixture code runs in a forked child of the oracle process; scoring fails closed when pcntl fork/wait is unavailable (in-process execution is limited to the developer self-check). Local channel separation is not an adversarial trust boundary.';

    return [
        'schema' => 1,
        'integrityModel' => 'local-accident-detection',
        'planned' => count($results),
        'executed' => $executed,
        'outcomes' => $outcomes,
        'passRate' => $executed === 0 ? null : $passed / $executed,
        'passRateWilson95' => wilsonInterval($passed, $executed),
        'groups' => $groups,
        'trials' => $results,
        'provenance' => [
            'manifestHash' => $manifestHash,
            'assignmentsHash' => $assignmentsHash,
            'gitCommit' => $gitCommit,
            'gitClean' => $gitClean,
        ],
        'protocol' => $protocol,
        'attestation' => $attestation,
        'claimEligibility' => false,
        'claimBlockers' => $claimBlockers,
        'missingMeasurements' => $attestation === null
            ? ['telemetry', 'externalIsolationAttestation', 'adapterEnforcementAttestation']
            : ['telemetry', 'adapterEnforcementAttestation'],
    ];
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (is_string($script) && realpath($script) === realpath(__FILE__)) {
    try {
        $rawArguments = $_SERVER['argv'] ?? [];
        if (! is_array($rawArguments) || ! array_is_list($rawArguments) || ! array_all($rawArguments, static fn (mixed $value): bool => is_string($value))) {
            throw new RuntimeException('Expected CLI arguments.');
        }
        $positionals = [];
        $protocolPath = null;
        $allowDirty = false;
        foreach (array_slice($rawArguments, 1) as $argument) {
            if ($argument === '--allow-dirty') {
                $allowDirty = true;

                continue;
            }
            if (str_starts_with($argument, '--protocol=')) {
                $protocolPath = substr($argument, 11);
                if ($protocolPath === '') {
                    throw new RuntimeException('Expected protocol file path after --protocol=.');
                }

                continue;
            }
            $positionals[] = $argument;
        }
        $mode = $positionals[0] ?? '';
        if ($mode === 'prepare' && count($positionals) >= 5) {
            $repetitions = $positionals[3];
            if (! ctype_digit($repetitions)) {
                throw new RuntimeException('Repetitions must be a positive integer.');
            }
            prepare($positionals[1], $positionals[2], (int) $repetitions, array_slice($positionals, 4), $protocolPath, $allowDirty);
        } elseif ($mode === 'run' && count($positionals) === 3 && $protocolPath === null && ! $allowDirty) {
            runTrials($positionals[1], $positionals[2]);
        } elseif ($mode === 'score' && count($positionals) === 2 && $protocolPath === null && ! $allowDirty) {
            $report = scoreTrials($positionals[1]);
            jsonWrite(canonicalDirectoryPath($positionals[1]).'/report.json', $report);
            echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
        } else {
            throw new RuntimeException('Usage: run.php prepare <control-dir> <workspaces-dir> <repetitions> <model> [<model>...] [--protocol=<file>] [--allow-dirty] | run <control-dir> <adapter> | score <control-dir>');
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage().PHP_EOL);
        exit(2);
    }
}
