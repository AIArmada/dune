<?php

declare(strict_types=1);

use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use Symfony\Component\Process\Process;

it('prepares balanced neutral trials without claiming agent performance', function (): void {
    duneFixture([], function (Project $project): void {
        $root = $project->root.'/experiment';
        $script = dirname(__DIR__).'/tools/evaluation/run.php';
        $prepare = new Process([PHP_BINARY, $script, 'prepare', $root, dirname(__DIR__), '1', 'model-a']);
        $prepare->mustRun();
        $assignments = json_decode((string) file_get_contents($root.'/assignments.json'), true, 512, JSON_THROW_ON_ERROR);
        $protocol = json_decode((string) file_get_contents($root.'/protocol.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($protocol['models'])->toBe(['model-a'])
            ->and($protocol['repetitions'])->toBe(1)
            ->and($protocol['harnessHashes']['tasks.json'])->toBe(hash_file('sha256', dirname(__DIR__).'/tools/evaluation/tasks.json'))
            ->and($protocol['policyHashes']['src'])->toMatch('/^[a-f0-9]{64}$/');
        expect($assignments)->toHaveCount(28)
            ->and(array_count_values(array_column($assignments, 'arm')))->toMatchArray(['none' => 7, 'guideline' => 7, 'skill' => 7, 'both' => 7]);
        foreach ($assignments as $trial) {
            $workspace = $root.'/workspaces/'.$trial['id'];
            $manifest = json_decode((string) file_get_contents($workspace.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            expect($manifest['repositories'][0]['url'])->toBe('../../tooling')
                ->and($manifest['repositories'][0]['options']['reference'])->toBe('config');
            expect($trial['id'])->toMatch('/^[a-f0-9]{24}$/')
                ->and(is_file($workspace.'/AGENTS.md'))->toBe(in_array($trial['arm'], ['guideline', 'both'], true))
                ->and(is_file($workspace.'/.agents/skills/dune-development/SKILL.md'))->toBe(in_array($trial['arm'], ['skill', 'both'], true))
                ->and(is_file($workspace.'/.agents/skills/dune-development/references/rules-and-remediation.md'))->toBe(in_array($trial['arm'], ['skill', 'both'], true))
                ->and(file_get_contents($workspace.'/phpunit.xml'))->toContain('cacheDirectory=".dune-evaluation-cache"');
        }
        expect(is_dir($root.'/tooling/tools/evaluation'))->toBeFalse()
            ->and(is_dir($root.'/tooling/resources/boost'))->toBeFalse()
            ->and(is_dir($root.'/tooling/resources/scaffold'))->toBeTrue()
            ->and(is_file($root.'/tooling/resources/scaffold/app/FeatureCatalog.php.stub'))->toBeTrue();
        $score = new Process([PHP_BINARY, $script, 'score', $root]);
        $score->mustRun();
        $report = json_decode($score->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['planned'])->toBe(28)
            ->and($report['executed'])->toBe(0)
            ->and($report['groups'])->toBe([]);
        $assignments[0]['prompt'] .= ' Unauthorized prompt alteration.';
        file_put_contents($root.'/assignments.json', json_encode($assignments, JSON_THROW_ON_ERROR));
        $tampered = new Process([PHP_BINARY, $script, 'score', $root]);
        $tampered->run();
        expect($tampered->isSuccessful())->toBeFalse()
            ->and($tampered->getErrorOutput())->toContain('Frozen trial assignments changed.');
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
    require_once dirname(__DIR__).'/tools/evaluation/integrity.php';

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
    require_once dirname(__DIR__).'/tools/evaluation/integrity.php';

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

it('rejects early-exit oracle outputs missing a valid nonce-bound JSON payload', function (): void {
    duneFixture([], function (Project $project): void {
        $tasks = json_decode((string) file_get_contents(dirname(__DIR__).'/tools/evaluation/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];
        $task = $tasks[0];
        $workspace = $project->root.'/workspace';
        foreach ($task['files'] as $path => $content) {
            $file = $workspace.'/'.$path;
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, $content);
        }
        symlink(dirname(__DIR__).'/vendor', $workspace.'/vendor');
        $repair = new Process([PHP_BINARY, dirname(__DIR__).'/tests/evaluation-fixture-adapter.php'], $workspace);
        $repair->mustRun();

        file_put_contents($workspace.'/app/Features/Billing/Actions/CalculateFee.php', <<<'PHP'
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
        $payload = json_encode(['nonce' => 'nonce-123', 'cases' => [100, 200]], JSON_THROW_ON_ERROR);
        $oracle = new Process([PHP_BINARY, dirname(__DIR__).'/tools/evaluation/oracle.php', $task['id'], $workspace, $payload], $workspace);
        $oracle->run();
        expect($oracle->isSuccessful())->toBeTrue()
            ->and(json_decode($oracle->getOutput(), true))->toBeNull();

        $root = $project->root.'/experiment';
        $script = dirname(__DIR__).'/tools/evaluation/run.php';
        new Process([PHP_BINARY, $script, 'prepare', $root, dirname(__DIR__), '1', 'model-a'])->mustRun();
        $assignments = json_decode((string) file_get_contents($root.'/assignments.json'), true, 512, JSON_THROW_ON_ERROR);
        $trial = array_first(array_filter($assignments, static fn (array $row): bool => $row['task'] === $task['id'] && $row['arm'] === 'none'));
        file_put_contents($root.'/assignments.json', json_encode([$trial], JSON_THROW_ON_ERROR));
        $protocolFile = $root.'/protocol.json';
        $protocol = json_decode((string) file_get_contents($protocolFile), true, 512, JSON_THROW_ON_ERROR);
        $protocol['assignmentHash'] = hash_file('sha256', $root.'/assignments.json');
        file_put_contents($protocolFile, json_encode($protocol, JSON_THROW_ON_ERROR));
        $trialDir = $root.'/workspaces/'.$trial['id'];
        mkdir($trialDir.'/vendor/bin', 0775, true);
        file_put_contents($trialDir.'/vendor/autoload.php', "<?php\nrequire ".var_export(dirname(__DIR__).'/vendor/autoload.php', true).";\n");
        file_put_contents($trialDir.'/vendor/bin/dune', "#!/usr/bin/env php\n<?php\nexit(0);\n");
        $installer = new Installer(new Project($trialDir));
        $installer->install();
        mkdir($trialDir.'/app/Features/Billing/Api', 0775, true);
        file_put_contents($trialDir.'/composer.lock', '{}');
        file_put_contents($trialDir.'/app/Features/Billing/Actions/CalculateFee.php', (string) file_get_contents($workspace.'/app/Features/Billing/Actions/CalculateFee.php'));
        file_put_contents($trialDir.'/app/Features/Billing/Api/FeeCalculator.php', (string) file_get_contents($workspace.'/app/Features/Billing/Api/FeeCalculator.php'));
        file_put_contents($trialDir.'/app/Features/Shipping/Actions/Quote.php', (string) file_get_contents($workspace.'/app/Features/Shipping/Actions/Quote.php'));
        mkdir($root.'/receipts');
        require_once dirname(__DIR__).'/tools/evaluation/integrity.php';
        $protected = ['composer.json', 'composer.lock', 'phpunit.xml', ...array_keys($installer->managedFiles()), ...array_keys($trial['testHashes'])];
        $protectedHashes = [];
        foreach ($protected as $path) {
            $protectedHashes[$path] = hash_file('sha256', $trialDir.'/'.$path);
        }
        file_put_contents($root.'/receipts/'.$trial['id'].'.json', json_encode([
            'agentExit' => 0,
            'durationMs' => 10,
            'protectedHashes' => $protectedHashes,
            'protectedTreeHashes' => protectedTreeHashes($trialDir),
        ], JSON_THROW_ON_ERROR));
        new Process([PHP_BINARY, $script, 'score', $root])->mustRun();
        $report = json_decode((string) file_get_contents($root.'/report.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($report['trials'][0]['gate'])->toBeTrue()
            ->and($report['trials'][0]['oracle'])->toBeFalse()
            ->and($report['trials'][0]['status'])->toBe('fail');
    });
});

it('compares complete paired trial matrices without counting unrun trials as failures', function (): void {
    require_once dirname(__DIR__).'/tools/evaluation/comparison.php';

    $protocol = ['models' => ['model-a'], 'tasks' => ['task-a'], 'arms' => ['both'], 'repetitions' => 3];
    $trial = static fn (int $repeat, string $status): array => [
        'model' => 'model-a',
        'task' => 'task-a',
        'arm' => 'both',
        'repeat' => $repeat,
        'status' => $status,
        'protectedFilesUnchanged' => true,
        'agentExit' => 0,
        'gate' => true,
        'oracle' => $status === 'pass',
        'durationMs' => $status === 'unrun' ? null : $repeat * 100,
    ];
    $baseline = [$trial(1, 'fail'), $trial(2, 'pass'), $trial(3, 'unrun')];
    $revised = [$trial(3, 'pass'), $trial(1, 'pass'), $trial(2, 'pass')];
    $report = compareTrialOutcomes($protocol, $baseline, $revised);
    $group = $report['groups']['["model-a","task-a","both"]'];
    expect($group['baseline']['planned'])->toBe(3)
        ->and($group['baseline']['executed'])->toBe(2)
        ->and($group['baseline']['outcomes']['oracle'])->toBe(1)
        ->and($group['baseline']['passRate'])->toBe(0.5)
        ->and($group['baseline']['medianDurationMs'])->toBe(150)
        ->and($group['baseline']['tokens'])->toBeNull()
        ->and($group['pairedExecuted'])->toBe(2)
        ->and($group['pairedGains'])->toBe(1)
        ->and($group['pairedLosses'])->toBe(0)
        ->and($group['pairedPassRateDifference'])->toBe(0.5)
        ->and($group['pairedDifferenceWilsonBonferroni95']['lower'])->toBeLessThan(0.5)
        ->and($group['pairedDifferenceWilsonBonferroni95']['upper'])->toBeGreaterThan(0.5)
        ->and($group['revised']['passRateWilson95']['lower'])->toBeGreaterThan(0.0);
    $unrun = [$trial(1, 'unrun'), $trial(2, 'unrun'), $trial(3, 'unrun')];
    $missing = compareTrialOutcomes($protocol, $unrun, $revised)['groups']['["model-a","task-a","both"]'];
    expect($missing['baseline']['passRate'])->toBeNull()
        ->and($missing['baseline']['passRateWilson95'])->toBeNull()
        ->and($missing['pairedDifferenceWilsonBonferroni95'])->toBeNull();
    expect(fn () => compareTrialOutcomes($protocol, array_slice($baseline, 0, 2), $revised))->toThrow(RuntimeException::class, 'matrix is incomplete')
        ->and(fn () => compareTrialOutcomes($protocol, [$baseline[0], $baseline[0], $baseline[2]], $revised))->toThrow(RuntimeException::class, 'duplicate comparison trial');
});

it('counterbalances matched policy trials and rejects altered pair schedules', function (): void {
    require_once dirname(__DIR__).'/tools/evaluation/comparison.php';

    $protocol = ['models' => ['model-a'], 'tasks' => ['task-a'], 'arms' => ['both'], 'repetitions' => 4];
    $trials = static fn (string $prefix): array => array_map(static fn (int $repeat): array => ['id' => $prefix.$repeat, 'model' => 'model-a', 'task' => 'task-a', 'arm' => 'both', 'repeat' => $repeat], range(1, 4));
    $baseline = $trials('b');
    $revised = array_reverse($trials('r'));
    $schedule = pairedTrialSchedule($protocol, $baseline, $revised);
    expect($schedule)->toHaveCount(4)
        ->and(array_count_values(array_column($schedule, 'first')))->toMatchArray(['baseline' => 2, 'revised' => 2]);
    foreach ($schedule as $pair) {
        expect(substr($pair['baseline'], 1))->toBe(substr($pair['revised'], 1));
    }
    validatePairSchedule(pairedTrialSchedule($protocol, $baseline, $revised), $schedule);
    $bad = $schedule;
    $bad[0]['revised'] = 'unmatched';
    expect(fn () => validatePairSchedule($schedule, $bad))->toThrow(RuntimeException::class, 'does not match');
    $bad = $schedule;
    $bad[1]['first'] = $bad[0]['first'];
    expect(fn () => validatePairSchedule($schedule, $bad))->toThrow(RuntimeException::class, 'must alternate');
});

it('reports only observed adapter telemetry and leaves absent measurements unavailable', function (): void {
    require_once dirname(__DIR__).'/tools/evaluation/comparison.php';

    $report = summarizeComparisonTrials([
        ['status' => 'pass', 'durationMs' => 100, 'telemetry' => ['toolCalls' => 0, 'inputTokens' => 100], 'firstAttempt' => ['status' => 'fail']],
        ['status' => 'pass', 'durationMs' => 200, 'telemetry' => ['toolCalls' => 4, 'inputTokens' => 200, 'outputTokens' => 10]],
        ['status' => 'unrun'],
    ]);
    expect($report['toolCalls'])->toBe(['reportedTrials' => 2, 'total' => 4])
        ->and($report['tokens']['input'])->toBe(['reportedTrials' => 2, 'total' => 300])
        ->and($report['tokens']['output'])->toBe(['reportedTrials' => 1, 'total' => 10])
        ->and($report['humanInterventions'])->toBeNull()
        ->and($report['firstAttemptsObserved'])->toBe(1)
        ->and($report['firstAttemptsPassed'])->toBe(0)
        ->and($report['firstAttemptPassRate'])->toBe(0);
});
