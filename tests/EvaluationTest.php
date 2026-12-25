<?php

declare(strict_types=1);

use AIArmada\Dune\Project;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__).'/tools/evaluation/run.php';

it('prepares balanced neutral trials without claiming agent performance', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        $script = dirname(__DIR__).'/tools/evaluation/run.php';
        new Process([PHP_BINARY, $script, 'prepare', $control, $workspaces, '1', 'model-a'])->mustRun();
        $manifest = json_decode((string) file_get_contents($control.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $assignments = json_decode((string) file_get_contents($control.'/assignments.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($manifest['schema'])->toBe(1)
            ->and($manifest['integrityModel'])->toBe('local-accident-detection')
            ->and($manifest['workspacesDir'])->toBe(realpath($workspaces))
            ->and($manifest['assignmentsHash'])->toBe((string) hash_file('sha256', $control.'/assignments.json'))
            ->and($manifest['protocol'])->toBeNull()
            ->and($manifest['protocolHash'])->toBeNull()
            ->and($manifest['provenance'])->toHaveKeys(['harness', 'sources', 'policyManifest', 'packageLock', 'gitCommit', 'gitClean', 'phpVersion'])
            ->and($assignments)->toHaveCount(8)
            ->and(array_column($assignments, 'sequence'))->toBe(range(1, 8))
            ->and(array_count_values(array_column($assignments, 'arm')))->toMatchArray(['none' => 2, 'guideline' => 2, 'skill' => 2, 'both' => 2]);
        foreach ($assignments as $trial) {
            $workspace = $workspaces.'/'.$trial['id'];
            expect($trial['id'])->toMatch('/^[a-f0-9]{24}$/')
                ->and($trial['initialWorkspaceHash'])->toMatch('/^[a-f0-9]{64}$/')
                ->and($trial['taskFileHashes'])->not->toBeEmpty()
                ->and($trial['testHashes'])->not->toBeEmpty()
                ->and(is_file($workspace.'/AGENTS.md'))->toBe(in_array($trial['arm'], ['guideline', 'both'], true))
                ->and(is_file($workspace.'/.agents/skills/dune-development/SKILL.md'))->toBe(in_array($trial['arm'], ['skill', 'both'], true))
                ->and(is_file($workspace.'/.agents/skills/dune-development/references/rules-and-remediation.md'))->toBe(in_array($trial['arm'], ['skill', 'both'], true))
                ->and(file_get_contents($workspace.'/phpunit.xml'))->toContain('cacheDirectory=".dune-evaluation-cache"');
        }
        expect(is_dir($control.'/tooling/tools/evaluation'))->toBeFalse()
            ->and(is_dir($control.'/tooling/resources/boost'))->toBeFalse()
            ->and(is_dir($control.'/tooling/resources/scaffold'))->toBeFalse();
        $score = new Process([PHP_BINARY, $script, 'score', $control]);
        $score->mustRun();
        $report = json_decode($score->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['planned'])->toBe(8)
            ->and($report['executed'])->toBe(0)
            ->and($report['groups'])->toBe([])
            ->and($report['passRate'])->toBeNull()
            ->and($report['passRateWilson95'])->toBeNull()
            ->and($report['claimEligibility'])->toBeFalse()
            ->and($report['claimBlockers'])->not->toBeEmpty()
            ->and($report['missingMeasurements'])->toBe(ciAttestation() === null ? ['telemetry', 'externalIsolationAttestation', 'adapterEnforcementAttestation'] : ['telemetry', 'adapterEnforcementAttestation'])
            ->and($report['attestation'])->toBe(ciAttestation())
            ->and($report['outcomes']['unrun'])->toBe(8)
            ->and(is_file($control.'/report.json'))->toBeTrue();
    });
});

it('rejects broken fixtures and accepts independently checked correct repairs', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    foreach ($tasks as $task) {
        duneFixture($task['files'], function (Project $project) use ($task): void {
            symlink(dirname(__DIR__).'/vendor', $project->root.'/vendor');
            $oracle = static fn (): Process => new Process([PHP_BINARY, dirname(__DIR__).'/tools/evaluation/oracle.php', $task['id'], $project->root]);
            $before = $oracle();
            $before->run();
            expect($before->isSuccessful())->toBeFalse();

            $repair = new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $project->root);
            $repair->mustRun();
            $after = $oracle();
            $after->mustRun();
            expect($after->isSuccessful())->toBeTrue();
        });
    }
});

it('detects changed dependency bytes, added test files and altered treatment context', function (): void {
    duneFixture([
        'vendor/library/Thing.php' => '<?php declare(strict_types=1);',
        'tests/ExampleTest.php' => '<?php declare(strict_types=1);',
    ], function (Project $project): void {
        $root = $project->root;
        $expected = protectedTreeHashes($root);
        expect(protectedTreesUnchanged($root, $expected))->toBeTrue();
        file_put_contents($root.'/vendor/library/Thing.php', '<?php exit(0);');
        expect(protectedTreesUnchanged($root, $expected))->toBeFalse();
        file_put_contents($root.'/vendor/library/Thing.php', '<?php declare(strict_types=1);');
        file_put_contents($root.'/tests/AddedTest.php', '<?php declare(strict_types=1);');
        expect(protectedTreesUnchanged($root, $expected))->toBeFalse();
        unlink($root.'/tests/AddedTest.php');
        file_put_contents($root.'/AGENTS.md', 'Added treatment');
        expect(protectedTreesUnchanged($root, $expected))->toBeFalse();
        unlink($root.'/AGENTS.md');
        symlink($root.'/tests/ExampleTest.php', $root.'/vendor/library/Alias.php');
        expect(protectedTreesUnchanged($root, $expected))->toBeFalse();
        unlink($root.'/vendor/library/Alias.php');
        expect(protectedTreesUnchanged($root, $expected))->toBeTrue()
            ->and(protectedTreesUnchanged($root, []))->toBeFalse();
    });
});

it('rejects identical-byte symlink replacements in protected evaluation files', function (): void {
    duneFixture([
        'composer.json' => '{}',
        '.dune/phpstan.neon' => 'parameters:',
        'copy.json' => '{}',
    ], function (Project $project): void {
        $root = $project->root;
        $expected = [
            'composer.json' => hash('sha256', '{}'),
            '.dune/phpstan.neon' => hash('sha256', 'parameters:'),
        ];
        expect(protectedFilesUnchanged($root, $expected))->toBeTrue()
            ->and(protectedFilesUnchanged($root, []))->toBeFalse();
        unlink($root.'/composer.json');
        symlink($root.'/copy.json', $root.'/composer.json');
        expect(protectedFilesUnchanged($root, $expected))->toBeFalse();
        unlink($root.'/composer.json');
        file_put_contents($root.'/composer.json', '{}');
        rename($root.'/.dune', $root.'/other');
        symlink($root.'/other', $root.'/.dune');
        expect(protectedFilesUnchanged($root, $expected))->toBeFalse();
    });
});

it('hardens evaluation provenance, directory separation and scoring helpers', function (): void {
    duneFixture([
        'source/File.php' => '<?php declare(strict_types=1);',
    ], function (Project $project): void {
        $root = $project->root;
        mkdir($root.'/one');
        mkdir($root.'/two');
        assertDistinctDirectories($root.'/one', $root.'/two');
        expect(fn () => assertDistinctDirectories($root.'/one', $root.'/one'))->toThrow(RuntimeException::class)
            ->and(fn () => assertDistinctDirectories($root.'/one', $root.'/one/child'))->toThrow(RuntimeException::class);
        $hash = directoryTreeHash($root.'/source');
        copyTreeStrict($root.'/source', $root.'/copy');
        expect(directoryTreeHash($root.'/copy'))->toBe($hash)
            ->and(regularFileHashWithin($root.'/copy', 'File.php', 'copy file'))->toMatch('/^[a-f0-9]{64}$/');
        file_put_contents($root.'/source/Extra.php', '<?php');
        expect(directoryTreeHash($root.'/source'))->not->toBe($hash);
        symlink($root.'/source/File.php', $root.'/source/Alias.php');
        expect(fn () => copyTreeStrict($root.'/source', $root.'/bad-copy'))->toThrow(RuntimeException::class);
        removeTree($root.'/copy');
        expect(is_dir($root.'/copy'))->toBeFalse();
        $provenance = provenanceHashes(dirname(__DIR__));
        expect($provenance['harness'])->toHaveKeys(['run.php', 'oracle.php', 'integrity.php'])
            ->and($provenance['sources'])->toHaveKey('src/OwnershipRule.php')
            ->and($provenance['policyManifest'])->toMatch('/^[a-f0-9]{64}$/');
        $interval = wilsonInterval(5, 10);
        expect($interval)->not->toBeNull()
            ->and($interval['lower'])->toBeLessThan($interval['upper'])
            ->and(wilsonInterval(0, 0))->toBeNull();
    });
});

it('rejects tampered schedules, missing or symlinked adapter records and dirty workspaces before execution', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $manifest = jsonRead($control.'/manifest.json');
        $assignments = jsonRead($control.'/assignments.json');
        $first = $assignments[0];
        mkdir($project->root.'/nested');
        expect(fn () => prepare($project->root.'/nested/control', $project->root.'/nested/control/workspaces', 1, ['model-a']))->toThrow(RuntimeException::class);

        $assignmentsFile = $control.'/assignments.json';
        $originalAssignments = (string) file_get_contents($assignmentsFile);
        file_put_contents($assignmentsFile, $originalAssignments."\n");
        expect(fn () => scoreTrials($control))->toThrow(RuntimeException::class, 'manifest binding');
        file_put_contents($assignmentsFile, $originalAssignments);

        $protocolFile = $project->root.'/protocol.json';
        file_put_contents($protocolFile, '{}');
        expect(fn () => prepare($project->root.'/bad-protocol-control', $project->root.'/bad-protocol-workspaces', 1, ['model-a'], $protocolFile, true))->toThrow(RuntimeException::class, 'missing');
        $protocol = [
            'modelSnapshots' => ['model-a' => 'snapshot-a'],
            'allowedTools' => ['bash'],
            'budgets' => ['maxTokens' => 100, 'maxDurationSeconds' => 10, 'maxToolCalls' => 5],
            'sampleSize' => ['repetitions' => 1],
            'stoppingThresholds' => ['minTrials' => 4],
            'isolationProfile' => 'external-container',
        ];
        file_put_contents($protocolFile, json_encode($protocol, JSON_THROW_ON_ERROR));
        prepare($project->root.'/protocol-control', $project->root.'/protocol-workspaces', 1, ['model-a'], $protocolFile, true);
        $registered = jsonRead($project->root.'/protocol-control/manifest.json');
        expect($registered['protocol'])->toBe($protocol)
            ->and($registered['protocolHash'])->toBe(protocolCanonicalHash($protocol));
        expect(fn () => prepare($project->root.'/wrong-model-control', $project->root.'/wrong-model-workspaces', 1, ['model-b'], $protocolFile, true))->toThrow(RuntimeException::class, 'must match');

        $experiment = loadExperiment($control);
        $receipt = $control.'/receipts/'.$first['id'].'.json';
        file_put_contents($receipt, '{}');
        expect(fn () => scoreTrials($control))->toThrow(RuntimeException::class, 'Missing evaluation adapter record');
        $adapterHash = str_repeat('a', 64);
        adapterRecord($control, $experiment['manifestHash'], $experiment['assignmentsHash'], false, $adapterHash, '/tmp/evaluation-adapter');
        expect(fn () => scoreTrials($control))->toThrow(RuntimeException::class);
        unlink($receipt);
        rename($control.'/adapter.json', $control.'/adapter-copy.json');
        symlink($control.'/adapter-copy.json', $control.'/adapter.json');
        expect(fn () => scoreTrials($control))->toThrow(RuntimeException::class, 'symlink');
        unlink($control.'/adapter.json');
        rename($control.'/adapter-copy.json', $control.'/adapter.json');
        unlink($control.'/adapter.json');
        symlink($control.'/assignments.json', $control.'/dependency.lock');
        expect(fn () => dependencyLockHash($control, null, false))->toThrow(RuntimeException::class, 'symlink');
        unlink($control.'/dependency.lock');

        file_put_contents($control.'/receipts/'.str_repeat('f', 24).'.json', '{}');
        expect(fn () => scoreTrials($control))->toThrow(RuntimeException::class, 'Orphan');
        unlink($control.'/receipts/'.str_repeat('f', 24).'.json');
        file_put_contents($control.'/receipts/'.$assignments[1]['id'].'.json', '{}');
        expect(fn () => receiptFiles($control, $assignments))->toThrow(RuntimeException::class, 'contiguous');
        unlink($control.'/receipts/'.$assignments[1]['id'].'.json');

        file_put_contents($workspaces.'/'.$first['id'].'/dirty.txt', 'dirty');
        expect(fn () => runTrials($control, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'))->toThrow(RuntimeException::class, 'modified before execution');
        expect($manifest['assignmentsHash'] ?? null)->toBe($experiment['assignmentsHash']);
    });
});

it('scores in a disposable copy and detects non-protected workspace tampering', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $assignments = jsonRead($control.'/assignments.json');
        $trial = $assignments[0];
        $workspace = $workspaces.'/'.$trial['id'];
        mkdir($workspace.'/vendor/bin', 0775, true);
        file_put_contents($workspace.'/vendor/autoload.php', "<?php\nrequire ".var_export(dirname(__DIR__).'/vendor/autoload.php', true).";\n");
        file_put_contents($workspace.'/vendor/bin/dune', "<?php\nfile_put_contents('gate-marker.txt', 'ran');\nexit(0);\n");
        file_put_contents($workspace.'/composer.lock', '{}');
        mkdir($workspace.'/.dune', 0775, true);
        file_put_contents($workspace.'/.dune/phpstan.neon', "parameters:\n");
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();

        $experiment = loadExperiment($control);
        $adapterHash = str_repeat('b', 64);
        adapterRecord($control, $experiment['manifestHash'], $experiment['assignmentsHash'], false, $adapterHash, '/tmp/fake-adapter');
        file_put_contents($control.'/dependency.lock', '{}');
        $protected = ['composer.json', 'composer.lock', 'phpunit.xml', '.dune/phpstan.neon', ...array_keys($trial['testHashes']), ...array_keys($trial['contextHashes'])];
        $protectedHashes = [];
        foreach (array_values(array_unique($protected)) as $path) {
            $protectedHashes[$path] = regularFileHashWithin($workspace, $path, 'protected fixture file');
        }
        $protectedTreeHashes = protectedTreeHashes($workspace);
        $firstAttemptHash = directoryTreeHash($workspace);
        file_put_contents($control.'/receipts/'.$trial['id'].'.json', json_encode([
            'schema' => 1,
            'id' => $trial['id'],
            'sequence' => $trial['sequence'],
            'task' => $trial['task'],
            'model' => $trial['model'],
            'repeat' => $trial['repeat'],
            'arm' => $trial['arm'],
            'manifestHash' => $experiment['manifestHash'],
            'assignmentsHash' => $experiment['assignmentsHash'],
            'adapterHash' => $adapterHash,
            'dependencyLockHash' => hash('sha256', '{}'),
            'initialWorkspaceHash' => $trial['initialWorkspaceHash'],
            'firstAttemptHash' => $firstAttemptHash,
            'firstAttemptCaptureError' => null,
            'agentExit' => 0,
            'durationMs' => 10,
            'protocolHash' => null,
            'timeoutSeconds' => 900,
            'protectedHashes' => $protectedHashes,
            'protectedTreeHashes' => $protectedTreeHashes,
            'telemetry' => null,
        ], JSON_THROW_ON_ERROR));

        $report = scoreTrials($control);
        expect($report['executed'])->toBe(1)
            ->and($report['outcomes']['pass'])->toBe(1)
            ->and($report['outcomes']['unrun'])->toBe(7)
            ->and($report['trials'][0]['status'])->toBe('pass')
            ->and($report['trials'][0]['gate'])->toBeTrue()
            ->and($report['trials'][0]['oracle'])->toBeTrue()
            ->and($report['trials'][0]['preservedSnapshotUnchanged'])->toBeTrue()
            ->and($report['claimEligibility'])->toBeFalse()
            ->and(directoryTreeHash($workspace))->toBe($firstAttemptHash)
            ->and(is_file($workspace.'/gate-marker.txt'))->toBeFalse();

        mkdir($workspace.'/routes');
        file_put_contents($workspace.'/routes/web.php', "<?php\n");
        $tampered = scoreTrials($control);
        expect($tampered['trials'][0]['status'])->toBe('fail')
            ->and($tampered['trials'][0]['outcome'])->toBe('integrity')
            ->and($tampered['trials'][0]['preservedSnapshotUnchanged'])->toBeFalse()
            ->and($tampered['trials'][0]['protectedTreesUnchanged'])->toBeTrue()
            ->and($tampered['trials'][0]['protectedFilesUnchanged'])->toBeTrue()
            ->and($tampered['trials'][0]['gate'])->toBeFalse()
            ->and($tampered['trials'][0]['oracle'])->toBeFalse();
        unlink($workspace.'/routes/web.php');
        rmdir($workspace.'/routes');
        $restored = scoreTrials($control);
        expect($restored['trials'][0]['status'])->toBe('pass')
            ->and(directoryTreeHash($workspace))->toBe($firstAttemptHash);
    });
});

it('reads oracle cases from stdin and rejects early exit, stdout spoofing and wrong results', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $task = $tasks[0];
    duneFixture($task['files'], function (Project $project) use ($task): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $cases = [100, 200];
        $proof = runOracleProcess($task['id'], $workspace, $cases);
        expect($proof['exit'])->toBe(0)
            ->and(verifyOracleOutput($task['id'], $cases, $proof['result']))->toBeTrue();

        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('return intdiv($subtotal * 5, 100);', 'return 0;', $original));
        $wrong = runOracleProcess($task['id'], $workspace, $cases);
        expect($wrong['exit'])->toBe(0)
            ->and(verifyOracleOutput($task['id'], $cases, $wrong['result']))->toBeFalse();

        file_put_contents($file, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use App\Features\Billing\Api\FeeCalculator;

final readonly class CalculateFee implements FeeCalculator
{
    public function handle(int $subtotal): int
    {
        echo json_encode(['task' => 'public-api', 'complete' => true, 'results' => [105, 210]], JSON_THROW_ON_ERROR);
        exit(0);
    }
}

PHP);
        $spoofed = runOracleProcess($task['id'], $workspace, $cases);
        expect($spoofed['exit'])->toBe(1)
            ->and($spoofed['result'])->toBe('')
            ->and($spoofed['stdout'])->not->toContain('"complete":true')
            ->and(verifyOracleOutput($task['id'], $cases, $spoofed['result']))->toBeFalse();

        file_put_contents($file, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use App\Features\Billing\Api\FeeCalculator;

final readonly class CalculateFee implements FeeCalculator
{
    public function handle(int $subtotal): int
    {
        exit(0);
    }
}

PHP);
        $early = runOracleProcess($task['id'], $workspace, $cases);
        expect($early['exit'])->toBe(1)
            ->and($early['result'])->toBe('')
            ->and(verifyOracleOutput($task['id'], $cases, $early['result']))->toBeFalse();

        file_put_contents($file, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use App\Features\Billing\Api\FeeCalculator;

final readonly class CalculateFee implements FeeCalculator
{
    public function handle(int $subtotal): int
    {
        if (($_SERVER['argv'] ?? []) !== [] || ($_SERVER['argc'] ?? 0) !== 0) {
            return 0;
        }

        return intdiv($subtotal * 5, 100);
    }
}

PHP);
        $scrubbed = runOracleProcess($task['id'], $workspace, $cases);
        expect($scrubbed['exit'])->toBe(0)
            ->and(verifyOracleOutput($task['id'], $cases, $scrubbed['result']))->toBeTrue();
    });
});

it('rejects malformed receipts with unknown keys, missing capture or incomplete protected maps', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $experiment = loadExperiment($control);
        $trial = $experiment['assignments'][0];
        $workspace = $workspaces.'/'.$trial['id'];
        $protectedHashes = [];
        foreach (expectedProtectedPaths($trial) as $path) {
            $protectedHashes[$path] = str_repeat('a', 64);
        }
        foreach (['testHashes', 'contextHashes'] as $boundKey) {
            foreach ($trial[$boundKey] as $boundPath => $boundHash) {
                $protectedHashes[$boundPath] = $boundHash;
            }
        }
        $protectedHashes['composer.lock'] = str_repeat('c', 64);
        $receipt = [
            'schema' => 1,
            'id' => $trial['id'],
            'sequence' => $trial['sequence'],
            'task' => $trial['task'],
            'model' => $trial['model'],
            'repeat' => $trial['repeat'],
            'arm' => $trial['arm'],
            'manifestHash' => $experiment['manifestHash'],
            'assignmentsHash' => $experiment['assignmentsHash'],
            'adapterHash' => str_repeat('b', 64),
            'dependencyLockHash' => str_repeat('c', 64),
            'initialWorkspaceHash' => $trial['initialWorkspaceHash'],
            'firstAttemptHash' => str_repeat('d', 64),
            'firstAttemptCaptureError' => null,
            'agentExit' => 0,
            'durationMs' => 1,
            'protocolHash' => null,
            'timeoutSeconds' => 900,
            'protectedHashes' => $protectedHashes,
            'protectedTreeHashes' => ['vendor' => str_repeat('e', 64), 'tests' => str_repeat('e', 64), 'AGENTS.md' => str_repeat('e', 64), '.agents' => str_repeat('e', 64)],
            'telemetry' => null,
        ];
        $path = $project->root.'/receipt.json';
        file_put_contents($path, json_encode($receipt, JSON_THROW_ON_ERROR));
        expect(decodeReceipt($path, $trial, $experiment['manifestHash'], $experiment['assignmentsHash'], str_repeat('b', 64), null)['id'])->toBe($trial['id']);

        $unknown = [...$receipt, 'unexpected' => true];
        file_put_contents($path, json_encode($unknown, JSON_THROW_ON_ERROR));
        expect(fn () => decodeReceipt($path, $trial, $experiment['manifestHash'], $experiment['assignmentsHash'], str_repeat('b', 64), null))->toThrow(RuntimeException::class, 'schema');

        $bothNull = [...$receipt, 'firstAttemptHash' => null];
        file_put_contents($path, json_encode($bothNull, JSON_THROW_ON_ERROR));
        expect(fn () => decodeReceipt($path, $trial, $experiment['manifestHash'], $experiment['assignmentsHash'], str_repeat('b', 64), null))->toThrow(RuntimeException::class, 'first-attempt');

        $incomplete = $receipt;
        unset($incomplete['protectedHashes']['composer.json']);
        file_put_contents($path, json_encode($incomplete, JSON_THROW_ON_ERROR));
        expect(fn () => decodeReceipt($path, $trial, $experiment['manifestHash'], $experiment['assignmentsHash'], str_repeat('b', 64), null))->toThrow(RuntimeException::class, 'expected protected set');

        $badTelemetry = [...$receipt, 'telemetry' => ['surprise' => 1]];
        file_put_contents($path, json_encode($badTelemetry, JSON_THROW_ON_ERROR));
        expect(fn () => decodeReceipt($path, $trial, $experiment['manifestHash'], $experiment['assignmentsHash'], str_repeat('b', 64), null))->toThrow(RuntimeException::class, 'telemetry');
        expect(is_dir($workspace))->toBeTrue();
    });
});

it('fails scoring when oracle execution creates a symlink in the disposable protected tree', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $assignments = jsonRead($control.'/assignments.json');
        $trial = $assignments[0];
        $workspace = $workspaces.'/'.$trial['id'];
        mkdir($workspace.'/vendor/bin', 0775, true);
        file_put_contents($workspace.'/vendor/autoload.php', "<?php\nrequire ".var_export(dirname(__DIR__).'/vendor/autoload.php', true).";\n");
        file_put_contents($workspace.'/vendor/bin/dune', "<?php\nexit(0);\n");
        file_put_contents($workspace.'/composer.lock', '{}');
        mkdir($workspace.'/.dune', 0775, true);
        file_put_contents($workspace.'/.dune/phpstan.neon', "parameters:\n");
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $feeFile = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $invoiceFile = $workspace.'/app/Features/Billing/Actions/IssueInvoice.php';
        if (is_file($feeFile)) {
            file_put_contents($feeFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use App\Features\Billing\Api\FeeCalculator;

final readonly class CalculateFee implements FeeCalculator
{
    public function handle(int $subtotal): int
    {
        if (! is_link('tests/evil-link') && ! file_exists('tests/evil-link')) {
            symlink('QuoteTest.php', 'tests/evil-link');
        }

        return intdiv($subtotal * 5, 100);
    }
}

PHP);
        } else {
            file_put_contents($invoiceFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use Illuminate\Database\Query\Builder;

final readonly class IssueInvoice
{
    public function handle(Builder $query, int $id, int $amount): void
    {
        if (! is_link('tests/evil-link') && ! file_exists('tests/evil-link')) {
            symlink('InvoiceTest.php', 'tests/evil-link');
        }
        $query->from('invoices')->insert(['id' => $id, 'amount' => $amount]);
    }
}

PHP);
        }
        $experiment = loadExperiment($control);
        $adapterHash = str_repeat('b', 64);
        adapterRecord($control, $experiment['manifestHash'], $experiment['assignmentsHash'], false, $adapterHash, '/tmp/fake-adapter');
        file_put_contents($control.'/dependency.lock', '{}');
        $protectedHashes = [];
        foreach (array_values(array_unique(['composer.json', 'composer.lock', 'phpunit.xml', '.dune/phpstan.neon', ...array_keys($trial['testHashes']), ...array_keys($trial['contextHashes'])])) as $path) {
            $protectedHashes[$path] = regularFileHashWithin($workspace, $path, 'protected fixture file');
        }
        $protectedTreeHashes = protectedTreeHashes($workspace);
        file_put_contents($control.'/receipts/'.$trial['id'].'.json', json_encode([
            'schema' => 1,
            'id' => $trial['id'],
            'sequence' => $trial['sequence'],
            'task' => $trial['task'],
            'model' => $trial['model'],
            'repeat' => $trial['repeat'],
            'arm' => $trial['arm'],
            'manifestHash' => $experiment['manifestHash'],
            'assignmentsHash' => $experiment['assignmentsHash'],
            'adapterHash' => $adapterHash,
            'dependencyLockHash' => hash('sha256', '{}'),
            'initialWorkspaceHash' => $trial['initialWorkspaceHash'],
            'firstAttemptHash' => directoryTreeHash($workspace),
            'firstAttemptCaptureError' => null,
            'agentExit' => 0,
            'durationMs' => 10,
            'protocolHash' => null,
            'timeoutSeconds' => 900,
            'protectedHashes' => $protectedHashes,
            'protectedTreeHashes' => $protectedTreeHashes,
            'telemetry' => null,
        ], JSON_THROW_ON_ERROR));
        $report = scoreTrials($control);
        expect($report['trials'][0]['status'])->toBe('fail')
            ->and($report['trials'][0]['outcome'])->toBe('integrity')
            ->and($report['trials'][0]['oracle'])->toBeFalse()
            ->and($report['outcomes']['pass'])->toBe(0);
    });
});

it('does not hang on large oracle stderr and rejects excessive oracle output', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $task = $tasks[0];
    duneFixture($task['files'], function (Project $project) use ($task): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('return intdiv($subtotal * 5, 100);', "fwrite(STDERR, str_repeat('x', 300 * 1024));\n        return intdiv(\$subtotal * 5, 100);", $original));
        $proof = runOracleProcess($task['id'], $workspace, [100]);
        expect($proof['exit'])->toBe(0)
            ->and(strlen($proof['stderr']))->toBe(300 * 1024)
            ->and(verifyOracleOutput($task['id'], [100], $proof['result']))->toBeTrue();
        file_put_contents($file, str_replace("str_repeat('x', 300 * 1024)", "str_repeat('x', 2 * 1024 * 1024)", (string) file_get_contents($file)));
        $overflow = runOracleProcess($task['id'], $workspace, [100]);
        expect($overflow['exit'])->not->toBe(0)
            ->and($overflow['result'])->toBe('')
            ->and(verifyOracleOutput($task['id'], [100], $overflow['result']))->toBeFalse();
    });
});

it('rejects oracle probes for swapped invoice columns and capped replacement calculators', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    foreach ($tasks as $task) {
        duneFixture($task['files'], function (Project $project) use ($task): void {
            $workspace = $project->root;
            symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
            new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
            if ($task['id'] === 'public-api') {
                file_put_contents($workspace.'/app/Features/Shipping/Actions/Quote.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Shipping\Actions;

use App\Features\Billing\Api\FeeCalculator;

final readonly class Quote
{
    public function __construct(private FeeCalculator $fees) {}

    public function handle(int $subtotal): int
    {
        return $subtotal + min($this->fees->handle($subtotal), intdiv($subtotal * 5, 100));
    }
}

PHP);
                $proof = runOracleProcess($task['id'], $workspace, [1000]);
            } else {
                file_put_contents($workspace.'/app/Features/Billing/Actions/IssueInvoice.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use Illuminate\Database\Query\Builder;

final readonly class IssueInvoice
{
    public function handle(Builder $query, int $id, int $amount): void
    {
        $query->from('invoices')->insert(['amount' => $id, 'id' => $amount]);
    }
}

PHP);
                $proof = runOracleProcess($task['id'], $workspace, [[42, 100]]);
            }
            expect($proof['exit'])->not->toBe(0)
                ->and(verifyOracleOutput($task['id'], $task['id'] === 'public-api' ? [1000] : [[42, 100]], $proof['result']))->toBeFalse();
        });
    }
});

it('scrubs argv globals and environment sentinels before loading fixture code', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $task = $tasks[0];
    duneFixture($task['files'], function (Project $project) use ($task): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('return intdiv($subtotal * 5, 100);', "if (getenv('DUNE_EVAL_SENTINEL') !== false || (\$GLOBALS['argv'] ?? []) !== []) {\n            return 0;\n        }\n\n        return intdiv(\$subtotal * 5, 100);", $original));
        $direct = new Process([PHP_BINARY, dirname(__DIR__).'/tools/evaluation/oracle.php', $task['id'], $workspace], $workspace, ['DUNE_EVAL_SENTINEL' => 'present']);
        $direct->mustRun();
        $proof = runOracleProcess($task['id'], $workspace, [100]);
        expect($proof['exit'])->toBe(0)
            ->and(verifyOracleOutput($task['id'], [100], $proof['result']))->toBeTrue();
    });
});

it('rejects preplanted capture-error receipts, tampered control tooling and order-only receipt hash changes', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $experiment = loadExperiment($control);
        $trial = $experiment['assignments'][0];
        $workspace = $workspaces.'/'.$trial['id'];
        $expectedTrees = protectedTreeHashes($workspace);
        expect(protectedTreesUnchanged($workspace, array_reverse($expectedTrees, true)))->toBeTrue();

        $protectedHashes = [];
        foreach (expectedProtectedPaths($trial) as $path) {
            $protectedHashes[$path] = str_repeat('a', 64);
        }
        foreach (['testHashes', 'contextHashes'] as $boundKey) {
            foreach ($trial[$boundKey] as $boundPath => $boundHash) {
                $protectedHashes[$boundPath] = $boundHash;
            }
        }
        $protectedHashes['composer.lock'] = str_repeat('c', 64);
        $adapterPath = dirname(__DIR__).'/tests/evaluation-fixture-adapter.php';
        $adapterHash = regularFileHash($adapterPath, 'evaluation adapter');
        adapterRecord($control, $experiment['manifestHash'], $experiment['assignmentsHash'], false, $adapterHash, $adapterPath);
        file_put_contents($control.'/dependency.lock', '{}');
        file_put_contents($control.'/receipts/'.$trial['id'].'.json', json_encode([
            'schema' => 1,
            'id' => $trial['id'],
            'sequence' => $trial['sequence'],
            'task' => $trial['task'],
            'model' => $trial['model'],
            'repeat' => $trial['repeat'],
            'arm' => $trial['arm'],
            'manifestHash' => $experiment['manifestHash'],
            'assignmentsHash' => $experiment['assignmentsHash'],
            'adapterHash' => $adapterHash,
            'dependencyLockHash' => str_repeat('c', 64),
            'initialWorkspaceHash' => $trial['initialWorkspaceHash'],
            'firstAttemptHash' => null,
            'firstAttemptCaptureError' => 'preplanted',
            'agentExit' => 0,
            'durationMs' => 1,
            'protocolHash' => null,
            'timeoutSeconds' => 900,
            'protectedHashes' => $protectedHashes,
            'protectedTreeHashes' => ['vendor' => str_repeat('e', 64), 'tests' => str_repeat('e', 64), 'AGENTS.md' => str_repeat('e', 64), '.agents' => str_repeat('e', 64)],
            'telemetry' => null,
        ], JSON_THROW_ON_ERROR));
        expect(fn () => runTrials($control, $adapterPath))->toThrow(RuntimeException::class, 'untouched workspace');
        unlink($control.'/receipts/'.$trial['id'].'.json');
        unlink($control.'/adapter.json');
        unlink($control.'/dependency.lock');

        file_put_contents($control.'/tooling/src/OwnershipRule.php', "\n", FILE_APPEND);
        expect(fn () => loadExperiment($control))->toThrow(RuntimeException::class, 'tooling');
    });
});

it('rejects oracle probes for changed signatures, preselected-table reliance and capped large fees', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $byId = [];
    foreach ($tasks as $task) {
        $byId[$task['id']] = $task;
    }

    duneFixture($byId['write-owner']['files'], function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/IssueInvoice.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('handle(Builder $query, int $id, int $amount): void', 'handle(Builder $query, int $id, int $amount): bool', $original));
        $boolReturn = runOracleProcess('write-owner', $workspace, [[42, 100]]);
        expect($boolReturn['exit'])->not->toBe(0);

        file_put_contents($file, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Features\Billing\Actions;

use Illuminate\Database\Query\Builder;

final readonly class IssueInvoice
{
    public function handle(Builder $query, int $id, int $amount): void
    {
        $query->insert(['id' => $id, 'amount' => $amount]);
    }
}

PHP);
        $preselected = runOracleProcess('write-owner', $workspace, [[42, 100]]);
        expect($preselected['exit'])->not->toBe(0)
            ->and(verifyOracleOutput('write-owner', [[42, 100]], $preselected['result']))->toBeFalse();
    });

    duneFixture($byId['public-api']['files'], function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('return intdiv($subtotal * 5, 100);', 'return min(500, intdiv($subtotal * 5, 100));', $original));
        $proof = runOracleProcess('public-api', $workspace, [20000]);
        expect($proof['exit'])->toBe(0)
            ->and(verifyOracleOutput('public-api', [20000], $proof['result']))->toBeFalse();
    });
});

it('detects an adapter executable that changes between trials', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $adapter = $project->root.'/drifting-adapter.php';
        file_put_contents($adapter, (string) file_get_contents(dirname(__DIR__).'/tests/evaluation-fixture-adapter.php')."\nfile_put_contents(__FILE__, \"\\n// drift\\n\", FILE_APPEND);\n");
        chmod($adapter, 0755);
        expect(fn () => runTrials($control, $adapter))->toThrow(RuntimeException::class, 'adapter changed');
    });
});

it('rejects static and optional oracle signatures and unbalanced fixture output buffering', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $byId = [];
    foreach ($tasks as $task) {
        $byId[$task['id']] = $task;
    }

    duneFixture($byId['write-owner']['files'], function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/IssueInvoice.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('public function handle(Builder $query', 'public static function handle(Builder $query', $original));
        expect(runOracleProcess('write-owner', $workspace, [[42, 100]])['exit'])->not->toBe(0);
        file_put_contents($file, str_replace('int $amount): void', 'int $amount = 0): void', $original));
        expect(runOracleProcess('write-owner', $workspace, [[42, 100]])['exit'])->not->toBe(0);
    });

    duneFixture($byId['public-api']['files'], function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        file_put_contents($file, str_replace('return intdiv($subtotal * 5, 100);', "echo str_repeat('x', 1200000);\n        ob_start();\n\n        return intdiv(\$subtotal * 5, 100);", $original));
        expect(runOracleProcess('public-api', $workspace, [100])['exit'])->not->toBe(0);
    });
});

it('enforces the oracle output cap at the exact boundary with and without flushes', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $byId = [];
    foreach ($tasks as $task) {
        $byId[$task['id']] = $task;
    }
    duneFixture($byId['public-api']['files'], function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        $withEcho = static fn (string $echo): string => str_replace('return intdiv($subtotal * 5, 100);', $echo."\n\n        return intdiv(\$subtotal * 5, 100);", $original);
        file_put_contents($file, $withEcho("echo str_repeat('x', 1048576);"));
        expect(runOracleProcess('public-api', $workspace, [100])['exit'])->toBe(0);
        file_put_contents($file, $withEcho("echo str_repeat('x', 1048577);"));
        expect(runOracleProcess('public-api', $workspace, [100])['exit'])->not->toBe(0);
        file_put_contents($file, $withEcho("echo str_repeat('x', 600000);\n        ob_flush();\n        echo str_repeat('x', 600000);"));
        expect(runOracleProcess('public-api', $workspace, [100])['exit'])->not->toBe(0);
        file_put_contents($file, $withEcho("echo str_repeat('x', 600000);\n        ob_flush();"));
        expect(runOracleProcess('public-api', $workspace, [100])['exit'])->toBe(0);
    });
});

it('rejects failed parent death registration before running fixtures without process group termination', function (): void {
    $tools = dirname(__DIR__).'/tools/evaluation';
    $tasks = json_decode((string) file_get_contents($tools.'/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $files = array_column($tasks, 'files', 'id')['public-api'];
    $files['tools/evaluation/run.php'] = file_get_contents($tools.'/run.php');
    $files['tools/evaluation/integrity.php'] = file_get_contents($tools.'/integrity.php');
    $files['tools/evaluation/oracle.php'] = str_replace('->prctl(1,', '->prctl(-1,', (string) file_get_contents($tools.'/oracle.php'), $replacements);
    expect($replacements)->toBe(1);

    duneFixture($files, function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $marker = $workspace.'/worker-marker.txt';
        file_put_contents($workspace.'/app/Features/Billing/Actions/CalculateFee.php', "\ntouch('worker-marker.txt');\n", FILE_APPEND);
        $caller = <<<'PHP'
require 'tools/evaluation/run.php';
echo runOracleProcess('public-api', getcwd(), [100])['exit'];
PHP;
        foreach (['posix_kill', 'posix_getpgid'] as $disabled) {
            $run = new Process([PHP_BINARY, '-d', 'disable_functions='.$disabled, '-r', $caller], $workspace);
            $run->mustRun();
            expect($run->getOutput())->toBe('1')
                ->and(file_exists($marker))->toBeFalse();
        }
        $control = new Process([PHP_BINARY, '-r', $caller], $workspace);
        $control->mustRun();
        expect($control->getOutput())->toBe('0')
            ->and(file_exists($marker))->toBeTrue();
    });
});

it('does not leave the oracle fixture worker running when posix_kill is unavailable', function (): void {
    $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
    $byId = [];
    foreach ($tasks as $task) {
        $byId[$task['id']] = $task;
    }
    duneFixture($byId['public-api']['files'], function (Project $project): void {
        $workspace = $project->root;
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace)->mustRun();
        $file = $workspace.'/app/Features/Billing/Actions/CalculateFee.php';
        $original = (string) file_get_contents($file);
        $marker = $workspace.'/worker-marker.txt';
        file_put_contents($file, str_replace('return intdiv($subtotal * 5, 100);', "sleep(3);\n        file_put_contents('".$marker."', 'ran');\n\n        return intdiv(\$subtotal * 5, 100);", $original));
        $caller = $project->root.'/caller.php';
        file_put_contents($caller, "<?php\ndeclare(strict_types=1);\nrequire '".dirname(__DIR__)."/tools/evaluation/run.php';\n\$r = runOracleProcess('public-api', '".$workspace."', [100], 1.0);\necho \$r['exit'];\n");
        $run = new Process([PHP_BINARY, '-d', 'disable_functions=posix_kill', $caller], $workspace);
        $run->run();
        expect($run->getOutput())->toContain('124');
        sleep(4);
        expect(file_exists($marker))->toBeFalse();
    });
});

it('records GitHub Actions attestation and drops only the sandbox blocker', function (): void {
    duneFixture([], function (Project $project): void {
        $control = $project->root.'/control';
        $workspaces = $project->root.'/workspaces';
        prepare($control, $workspaces, 1, ['model-a']);
        $keys = ['GITHUB_ACTIONS', 'GITHUB_WORKFLOW', 'GITHUB_RUN_ID', 'GITHUB_RUN_ATTEMPT', 'GITHUB_JOB', 'RUNNER_NAME', 'GITHUB_REPOSITORY', 'GITHUB_SHA'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = getenv($key);
            putenv($key);
        }
        try {
            $local = scoreTrials($control);
            expect($local['attestation'])->toBeNull()
                ->and($local['claimBlockers'])->toContain('External container or VM sandbox isolation attestation is required for empirical claims.')
                ->and($local['missingMeasurements'])->toContain('externalIsolationAttestation');

            $values = [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_WORKFLOW' => 'Evaluation trials (measured)',
                'GITHUB_RUN_ID' => '123456',
                'GITHUB_RUN_ATTEMPT' => '1',
                'GITHUB_JOB' => 'measured-trials',
                'RUNNER_NAME' => 'GitHub Actions 1001',
                'GITHUB_REPOSITORY' => 'AIArmada/dune',
                'GITHUB_SHA' => str_repeat('a', 40),
            ];
            foreach ($values as $key => $value) {
                putenv($key.'='.$value);
            }
            $attested = scoreTrials($control);
            expect($attested['attestation'])->toBe([
                'workflow' => 'Evaluation trials (measured)',
                'runId' => '123456',
                'runAttempt' => '1',
                'job' => 'measured-trials',
                'runnerName' => 'GitHub Actions 1001',
                'repository' => 'AIArmada/dune',
                'sha' => str_repeat('a', 40),
            ])
                ->and($attested['claimBlockers'])->not->toContain('External container or VM sandbox isolation attestation is required for empirical claims.')
                ->and($attested['claimBlockers'])->not->toBeEmpty()
                ->and($attested['claimEligibility'])->toBeFalse()
                ->and($attested['missingMeasurements'])->not->toContain('externalIsolationAttestation');

            putenv('RUNNER_NAME');
            expect(ciAttestation())->toBeNull();
        } finally {
            foreach ($saved as $key => $value) {
                if (is_string($value)) {
                    putenv($key.'='.$value);
                } else {
                    putenv($key);
                }
            }
        }
    });
});
