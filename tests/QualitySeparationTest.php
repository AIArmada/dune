<?php

declare(strict_types=1);

use AIArmada\Dune\CatalogSet;
use AIArmada\Dune\Diagnostics;
use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;
use Symfony\Component\Process\Process;

it('runs the architecture gate without consumer formatting or refactoring tools', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry {}',
        'vendor/autoload.php' => '<?php',
        'vendor/phpstan/phpstan/phpstan.phar' => '<?php echo \'{"files":[],"errors":[],"totals":{"errors":0,"file_errors":0}}\';',
    ], function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        expect($installer->managedFiles()['.dune/phpstan.neon'])->toContain('customRulesetUsed: true')
            ->not->toContain('level:', 'ignoreErrors:');
        expect(is_file($project->root.'/vendor/bin/pint'))->toBeFalse()
            ->and(is_file($project->root.'/vendor/bin/rector'))->toBeFalse();
        $check = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'check'], $project->root);
        expect($check->run())->toBe(0);
    });
});

it('classifies unexpected PHPStan errors as blocked analysis rather than Dune violations', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $path = $project->root.'/app/Features/Billing/Actions/Issue.php';
        $json = json_encode([
            'totals' => ['errors' => 1, 'file_errors' => 2],
            'files' => [$path => ['errors' => 2, 'messages' => [
                ['message' => 'Unresolved resource.', 'line' => 3, 'identifier' => 'architecture.writeOwner.unknown'],
                ['message' => 'Unexpected analysis error.', 'line' => 4, 'identifier' => 'phpstan.internal'],
            ]]],
            'errors' => ['Analysis incomplete.'],
        ], JSON_THROW_ON_ERROR);
        $result = $diagnostics->phpstan($json, 1);
        expect(array_column($result['findings'], 'classification'))->toBe(['unknown'])
            ->and($result['blockers'])->toHaveCount(2)
            ->and($result['blockers'][1])->toContain('phpstan.internal', 'Unexpected analysis error.');
    });
});
