<?php

declare(strict_types=1);

it('ships Dune guidance and the source comment review in the official Boost discovery paths', function (): void {
    $root = dirname(__DIR__).'/resources/boost';
    $guideline = file_get_contents($root.'/guidelines/core.blade.php');
    $skill = file_get_contents($root.'/skills/dune-development/SKILL.md');
    $rules = $root.'/skills/dune-development/references/rules-and-remediation.md';
    $references = [
        $root.'/skills/dune-development/references/bootstrap-and-conversion.md',
        $rules,
        $root.'/skills/dune-development/references/verification-and-ci.md',
    ];
    $review = explode("\n## ", (string) strstr((string) file_get_contents($rules), '## Source comment review'), 2)[0];
    expect($guideline)->toBeString()->toContain('vendor/bin/dune ci', 'consumer-owned quality', 'bootstrap-and-conversion.md', 'vendor/bin/dune rules', '<!-- dune:guidelines:start -->', '<!-- dune:guidelines:end -->', 'Agent-first: minimize architectural ambiguity', 'One canonical path per responsibility')
        ->and(substr_count($guideline, 'vendor/bin/dune rules'))->toBe(1)
        ->and($guideline)->toContain('no-comments review')
        ->and($skill)->toBeString()->toStartWith("---\nname: dune-development\n")
        ->and($skill)->toContain('install --dry-run', 'vendor/bin/dune ci', 'bootstrap-and-conversion.md', 'Agent-first decision rule', 'confirmed foreign mutations block', 'Unknown targets remain visible')
        ->and($skill)->toContain('references/rules-and-remediation.md#source-comment-review');

    expect($review)->toContain('### Allowed exceptions', '### Independent review', 'report it as pending', '`no-suppression`')
        ->not->toMatch('~https?://~');

    foreach ($references as $reference) {
        expect(is_file($reference))->toBeTrue()
            ->and(trim((string) file_get_contents($reference)))->not->toBe('');
    }
});
