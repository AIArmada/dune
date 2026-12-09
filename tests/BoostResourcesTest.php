<?php

declare(strict_types=1);

it('ships bounded Boost context in the official package discovery paths', function (): void {
    $root = dirname(__DIR__).'/resources/boost';
    $guideline = file_get_contents($root.'/guidelines/core.blade.php');
    $skill = file_get_contents($root.'/skills/dune-development/SKILL.md');
    $references = [
        $root.'/skills/dune-development/references/bootstrap-and-conversion.md',
        $root.'/skills/dune-development/references/rules-and-remediation.md',
        $root.'/skills/dune-development/references/verification-and-ci.md',
    ];
    expect($guideline)->toBeString()->toContain('composer ci', 'composer test', 'bootstrap-and-conversion.md', 'vendor/bin/dune rules', '<!-- dune:guidelines:start -->', '<!-- dune:guidelines:end -->', 'Agent-first: minimize architectural ambiguity', 'One canonical path per responsibility')
        ->and(substr_count($guideline, 'vendor/bin/dune rules'))->toBe(1)
        ->and(strlen($guideline))->toBeLessThanOrEqual(512)
        ->and($skill)->toBeString()->toStartWith("---\nname: dune-development\n")
        ->and($skill)->toContain('install --dry-run', 'composer ci', 'bootstrap-and-conversion.md', 'Agent-first decision rule', 'fail-closed proof')
        ->and(strlen($skill))->toBeLessThanOrEqual(2048);

    foreach ($references as $reference) {
        expect(is_file($reference))->toBeTrue()
            ->and(trim((string) file_get_contents($reference)))->not->toBe('');
    }
});
