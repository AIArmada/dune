<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;
use AIArmada\Dune\DiagnosticRules;
use Symfony\Component\Process\Process;

it('maps every registered architecture rule to the source audit without claiming universal enforcement', function (): void {
    $coverage = json_decode((string) file_get_contents(dirname(__DIR__).'/resources/rule-coverage.json'), true, 512, JSON_THROW_ON_ERROR);
    $mapped = array_merge(...array_column($coverage['rules'], 'enforcement'));
    expect(array_diff(array_keys(Architecture::RULES), $mapped))->toBe([])
        ->and(array_unique(array_column($coverage['rules'], 'id')))->toHaveCount(count($coverage['rules']));
    $root = dirname(__DIR__);
    $help = new Process([PHP_BINARY, $root.'/bin/dune', '--help'], $root);
    $help->mustRun();
    preg_match_all('/^\s*(?:Usage: )?dune ([a-z][a-z:-]*(?:\|[a-z][a-z:-]*)*)/m', $help->getOutput(), $groups);
    $commands = array_merge(...array_map(static fn (string $group): array => explode('|', $group), $groups[1]));
    foreach ($coverage['rules'] as $row) {
        foreach ($row['enforcement'] as $entry) {
            expect(in_array($entry, [...array_keys(Architecture::RULES), ...$commands], true) || file_exists(dirname(__DIR__).'/'.$entry))->toBeTrue($entry);
        }
        expect($row['source'])->not->toBeEmpty()
            ->and($row['status'])->toBeIn(['enforced', 'partial', 'judgment', 'pending'])
            ->and($row['limitation'])->not->toBeEmpty();
        foreach ($row['evidence'] as $evidence) {
            expect($evidence)->toStartWith('tests/')
                ->and(is_file(dirname(__DIR__).'/'.$evidence))->toBeTrue();
        }
        if (in_array($row['status'], ['enforced', 'partial'], true)) {
            expect($row['enforcement'])->not->toBeEmpty()
                ->and($row['evidence'])->not->toBeEmpty();
        }
    }
});

it('keeps the published rule descriptions and agent remediation aligned with the executable registry', function (): void {
    $root = dirname(__DIR__);
    $expected = array_keys(Architecture::RULES);
    sort($expected, SORT_STRING);
    foreach (['docs/architectural-rules.md', 'resources/boost/skills/dune-development/references/rules-and-remediation.md'] as $path) {
        $content = (string) file_get_contents($root.'/'.$path);
        preg_match_all('/^\| \x60([A-Za-z0-9.:-]+)\x60 \|/m', $content, $matches);
        $documented = $matches[1];
        sort($documented, SORT_STRING);
        expect($documented)->toBe($expected);
    }
    expect((string) file_get_contents($root.'/AGENTS.md'))->toBe(str_replace('vendor/bin/dune', 'bin/dune', (string) file_get_contents($root.'/resources/boost/guidelines/core.blade.php')));
    $files = ['SKILL.md', 'references/bootstrap-and-conversion.md', 'references/laravel-native-first.md', 'references/rules-and-remediation.md', 'references/verification-and-ci.md'];
    foreach ($files as $path) {
        expect((string) file_get_contents($root.'/.agents/skills/dune-development/'.$path))->toBe(str_replace('vendor/bin/dune', 'bin/dune', (string) file_get_contents($root.'/resources/boost/skills/dune-development/'.$path)));
    }
});

it('publishes remediation guidance for every active Dune rule', function (): void {
    expect(array_keys(DiagnosticRules::POLICIES))->toEqualCanonicalizing(array_keys(Architecture::RULES));
    foreach (DiagnosticRules::POLICIES as $policy) {
        expect($policy['remediation'])->not->toBeEmpty()
            ->and($policy['correct_example'])->not->toBeEmpty()
            ->and($policy['incorrect_example'])->not->toBeEmpty()
            ->and($policy['forbidden'])->not->toBeEmpty();
    }
});
