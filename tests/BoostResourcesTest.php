<?php

declare(strict_types=1);

it('ships bounded Boost context in the official package discovery paths', function (): void {
    $root = dirname(__DIR__).'/resources/boost';
    $guideline = file_get_contents($root.'/guidelines/core.blade.php');
    $skill = file_get_contents($root.'/skills/dune-development/SKILL.md');
    expect($guideline)->toBeString()->toContain('composer test')
        ->and(strlen($guideline))->toBeLessThanOrEqual(512)
        ->and($skill)->toBeString()->toStartWith("---\nname: dune-development\n")
        ->and(strlen($skill))->toBeLessThanOrEqual(2048);
});
