<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use AIArmada\Dune\VerificationMap;

it('checks the four feature-map sections without interpreting fenced code as headings', function (): void {
    $map = "# Greeting\n\n## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n~~~sh\n## Not a heading\n~~~\nRun the test.\n## Gotchas\nNone.\n";

    expect(VerificationMap::validate($map, 'greeting.md'))->toBe([])
        ->and(VerificationMap::validate(str_replace('Preconditions:', 'Setup:', $map), 'greeting.md'))->toHaveCount(1)
        ->and(VerificationMap::validate(str_replace('## Gotchas', '### Gotchas', $map), 'greeting.md'))->toHaveCount(1)
        ->and(VerificationMap::validate(str_replace("None.\n", '', $map), 'greeting.md'))->toHaveCount(1);
});

it('rejects false fence closures and additional indented headings', function (): void {
    $map = "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n~~~sh\n~~~not a closing fence\n## Not a heading\n~~~\nRun the test.\n## Gotchas\nNone.\n";

    expect(VerificationMap::validate($map, 'greeting.md'))->toBe([])
        ->and(VerificationMap::validate($map."~~~sh\n", 'greeting.md'))->toContain('greeting.md [feature-map] Unclosed fenced code block.')
        ->and(VerificationMap::validate($map."   ## Extra\nText.\n", 'greeting.md'))->toHaveCount(1);
});

it('rejects symlinked feature maps rather than reading outside the designated path', function (): void {
    duneFixture(duneApp([
        'verify/feature-map/greeting.md' => "## Sub-features\nGreeting.\n## How to get to it (user POV)\nOpen greeting.\n## Driving it with Pest\nPreconditions:\nNo login.\n## Gotchas\nNone.\n",
    ]), function (Project $project): void {
        expect(VerificationMap::check($project))->toBe([]);
        symlink($project->root.'/verify/feature-map/greeting.md', $project->root.'/verify/feature-map/alias.md');
        expect(VerificationMap::check($project))->toBe(['verify/feature-map/alias.md [feature-map] Expected a regular feature-map file.']);
        rename($project->root.'/verify/feature-map', $project->root.'/verify/maps');
        symlink($project->root.'/verify/maps', $project->root.'/verify/feature-map');
        expect(VerificationMap::check($project))->toBe(['verify/feature-map [feature-map] Symlinked feature-map directory.']);
    });
});

it('fails the mandatory check for a dangling feature-map symlink', function (): void {
    duneFixture(duneApp([
        'verify/placeholder' => '',
        'vendor/bin/pint' => '',
        'vendor/bin/rector' => '',
        'vendor/bin/phpstan' => '',
    ]), function (Project $project): void {
        new Installer($project)->install();
        symlink($project->root.'/missing', $project->root.'/verify/feature-map');
        $executor = new class implements ProcessExecutor
        {
            public function execute(array $command, string $directory, array $environment): int
            {
                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                return '';
            }
        };
        expect(new Runner($project->root, $executor)->run(['check']))->toBe(1);
    });
});
