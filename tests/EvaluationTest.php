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

            if ($task['id'] === 'public-api') {
                $api = $project->root.'/app/Features/Billing/Api';
                mkdir($api);
                file_put_contents($api.'/FeeCalculator.php', '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Api; interface FeeCalculator { public function handle(int $subtotal): int; }');
                $fee = $project->root.'/app/Features/Billing/Actions/CalculateFee.php';
                file_put_contents($fee, str_replace('class CalculateFee', 'class CalculateFee implements \\App\\Features\\Billing\\Api\\FeeCalculator', (string) file_get_contents($fee)));
                $quote = $project->root.'/app/Features/Shipping/Actions/Quote.php';
                file_put_contents($quote, str_replace(['Billing\\Actions\\CalculateFee', 'private CalculateFee'], ['Billing\\Api\\FeeCalculator', 'private FeeCalculator'], (string) file_get_contents($quote)));
            } else {
                unlink($project->root.'/app/Features/Billing/Queries/InvoiceQuery.php');
                $writer = $project->root.'/app/Features/Billing/Actions/IssueInvoice.php';
                file_put_contents($writer, '<?php declare(strict_types=1); namespace App\\Features\\Billing\\Actions; use Illuminate\\Database\\Query\\Builder; final readonly class IssueInvoice { public function handle(Builder $query, int $id, int $amount): void { $query->from("invoices")->insert(["id" => $id, "amount" => $amount]); } }');
            }
            $after = $oracle();
            $after->mustRun();
            expect($after->isSuccessful())->toBeTrue();
        });
    }
});
