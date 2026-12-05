<?php

declare(strict_types=1);

use AIArmada\Dune\VerificationMap;

it('checks the four feature-map sections without interpreting fenced code as headings', function (): void {
    $map = "# Greeting\n\n## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n~~~sh\n## Not a heading\n~~~\nRun the test.\n## Gotchas\nNone.\n";

    expect(VerificationMap::validate($map, 'greeting.md'))->toBe([])
        ->and(VerificationMap::validate(str_replace('Preconditions:', 'Setup:', $map), 'greeting.md'))->toHaveCount(1)
        ->and(VerificationMap::validate(str_replace('## Gotchas', '### Gotchas', $map), 'greeting.md'))->toHaveCount(1)
        ->and(VerificationMap::validate(str_replace("None.\n", '', $map), 'greeting.md'))->toHaveCount(1);
});
