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
            ->toContain('level: 8', "identifier: 'missingType.generics'");
        expect(is_file($project->root.'/vendor/bin/pint'))->toBeFalse()
            ->and(is_file($project->root.'/vendor/bin/rector'))->toBeFalse();
        $check = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'check'], $project->root);
        expect($check->run())->toBe(0);
    });
});

it('separates native type violations, unresolved ownership and actual PHPStan failures', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $path = $project->root.'/app/Features/Billing/Actions/Issue.php';
        $json = json_encode([
            'totals' => ['errors' => 1, 'file_errors' => 3],
            'files' => [$path => ['errors' => 3, 'messages' => [
                ['message' => 'Unresolved resource.', 'line' => 3, 'identifier' => 'architecture.writeOwner.unknown'],
                ['message' => 'Unexpected analysis error.', 'line' => 4, 'identifier' => 'phpstan.internal'],
                ['message' => 'Nullable argument.', 'line' => 5, 'identifier' => 'argument.type'],
            ]]],
            'errors' => ['Analysis incomplete.'],
        ], JSON_THROW_ON_ERROR);
        $result = $diagnostics->phpstan($json, 1);
        expect(array_column($result['findings'], 'classification'))->toBe(['unknown', 'violation'])
            ->and($result['findings'][1]['rule'])->toBe('argument.type')
            ->and($result['blockers'])->toHaveCount(2)
            ->and($result['blockers'][1])->toContain('phpstan.internal', 'Unexpected analysis error.');
    });
});

it('enforces real PHPStan level eight with only the missing generic declaration exception', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => <<<'PHP'
<?php
namespace Example\Library;
class Entry
{
    public function collect(): \ArrayObject
    {
        return new \ArrayObject([1]);
    }

    /** @param list<int>|null $values */
    public function countValues(?array $values): int
    {
        return count($values);
    }
}
PHP,
        'phpstan.neon' => "parameters:\n    level: 0\n    ignoreErrors:\n        - '#.*#'\n",
        'vendor/autoload.php' => '<?php',
    ], function (Project $project): void {
        mkdir($project->root.'/vendor/phpstan/phpstan', 0775, true);
        symlink(dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', $project->root.'/vendor/phpstan/phpstan/phpstan.phar');
        $installer = new Installer($project);
        $installer->install();
        $command = [PHP_BINARY, dirname(__DIR__).'/bin/dune', 'check'];
        $bad = new Process($command, $project->root);
        expect($bad->run())->toBe(1)
            ->and($bad->getErrorOutput())->toContain('argument.type', 'count')
            ->not->toContain('missingType.generics');
        $diagnose = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($diagnose->run())->toBe(1);
        $report = json_decode($diagnose->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['status'])->toBe('violations')
            ->and($report['blockers'])->toBe([])
            ->and(array_column($report['findings'], 'rule'))->toBe(['argument.type']);
        $file = $project->root.'/src/Entry.php';
        file_put_contents($file, str_replace('count($values)', 'count($values ?? [])', (string) file_get_contents($file)));
        $good = new Process($command, $project->root);
        expect($good->run())->toBe(0, $good->getErrorOutput())
            ->and(file_get_contents($project->root.'/phpstan.neon'))->toContain('level: 0');
        $profile = $project->root.'/.dune/phpstan.neon';
        file_put_contents($profile, str_replace('level: 8', 'level: 0', (string) file_get_contents($profile)));
        $drift = new Process($command, $project->root);
        expect($drift->run())->not->toBe(0)
            ->and($drift->getErrorOutput())->toContain('.dune/phpstan.neon');
    });
});
