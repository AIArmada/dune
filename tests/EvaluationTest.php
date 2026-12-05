<?php

declare(strict_types=1);

use AIArmada\Dune\Project;
use Symfony\Component\Process\Process;

it('prepares balanced neutral trials without claiming agent performance', function (): void {
    duneFixture([], function (Project $project): void {
        $root = $project->root.'/experiment';
        $script = dirname(__DIR__).'/tools/evaluation/run.php';
        $prepare = new Process([PHP_BINARY, $script, 'prepare', $root, '1', 'model-a']);
        $prepare->mustRun();
        $assignments = json_decode((string) file_get_contents($root.'/assignments.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($assignments)->toHaveCount(8)
            ->and(array_count_values(array_column($assignments, 'arm')))->toMatchArray(['none' => 2, 'guideline' => 2, 'skill' => 2, 'both' => 2]);
        foreach ($assignments as $trial) {
            $workspace = $root.'/workspaces/'.$trial['id'];
            expect($trial['id'])->toMatch('/^[a-f0-9]{24}$/')
                ->and(is_file($workspace.'/AGENTS.md'))->toBe(in_array($trial['arm'], ['guideline', 'both'], true))
                ->and(is_file($workspace.'/.agents/skills/dune-development/SKILL.md'))->toBe(in_array($trial['arm'], ['skill', 'both'], true));
        }
        expect(is_dir($root.'/tooling/tools/evaluation'))->toBeFalse()
            ->and(is_dir($root.'/tooling/resources/boost'))->toBeFalse();
        $score = new Process([PHP_BINARY, $script, 'score', $root]);
        $score->mustRun();
        $report = json_decode($score->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['planned'])->toBe(8)
            ->and($report['executed'])->toBe(0)
            ->and($report['groups'])->toBe([]);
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
