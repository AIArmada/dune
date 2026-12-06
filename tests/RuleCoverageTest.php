<?php

declare(strict_types=1);

use AIArmada\Dune\Architecture;

it('maps every registered architecture rule to the source audit without claiming universal enforcement', function (): void {
    $coverage = json_decode((string) file_get_contents(dirname(__DIR__).'/resources/rule-coverage.json'), true, 512, JSON_THROW_ON_ERROR);
    $mapped = array_merge(...array_column($coverage['rules'], 'enforcement'));
    expect(array_diff(array_keys(Architecture::RULES), $mapped))->toBe([])
        ->and(array_unique(array_column($coverage['rules'], 'id')))->toHaveCount(count($coverage['rules']));
    foreach ($coverage['rules'] as $row) {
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
