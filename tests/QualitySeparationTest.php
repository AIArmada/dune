<?php

declare(strict_types=1);

use AIArmada\Dune\AnalysisEvidence;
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

it('uses native local type evidence without importing consumer enforcement settings', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => <<<'PHP'
<?php
namespace Example\Library;
final class Entry
{
    public function value(\External\Sdk $sdk): int
    {
        return $sdk->value();
    }
}
PHP,
        'vendor/autoload.php' => '<?php',
        'phpstan.neon' => "includes:\n    - types.neon\nparameters:\n    level: 0\n    ignoreErrors:\n        - '#.*#'\n    excludePaths:\n        analyseAndScan:\n            - src\n    treatPhpDocTypesAsCertain: false\n    paths:\n        - evidence/Harness.php\n",
        'types.neon' => "parameters:\n    stubFiles:\n        - evidence/Sdk.stub.php\n    scanFiles:\n        - evidence/Sdk.php\n",
        'evidence/Sdk.php' => '<?php namespace External; final class Sdk { /** @return string */ public function value() { return 1; } }',
        'evidence/Sdk.stub.php' => '<?php namespace External; final class Sdk { /** @return int */ public function value() {} }',
        'src/EntryTrait.php' => '<?php namespace Example\Library; trait EntryTrait { public function id(): int { return 1; } }',
        'evidence/Harness.php' => '<?php namespace Evidence; final class Harness { use \Example\Library\EntryTrait; public function invalid(): int { return "bad"; } }',
    ], function (Project $project): void {
        mkdir($project->root.'/vendor/phpstan/phpstan', 0775, true);
        symlink(dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', $project->root.'/vendor/phpstan/phpstan/phpstan.phar');
        $installer = new Installer($project);
        $profile = $installer->managedFiles()['.dune/phpstan.neon'];
        expect($profile)->toContain('level: 8', 'evidence/Sdk.stub.php', 'evidence/Sdk.php')
            ->not->toContain('#.*#', 'excludePaths', 'treatPhpDocTypesAsCertain');
        $installer->install();
        $command = [PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'];
        $process = new Process($command, $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['blockers'])->toBe([])
            ->and(array_column($report['findings'], 'file'))->toBe(['evidence/Harness.php'])
            ->and(array_column($report['findings'], 'rule'))->toBe(['return.type']);
        file_put_contents($project->root.'/evidence/Harness.php', '<?php namespace Evidence; final class Harness { use \Example\Library\EntryTrait; public function value(): int { return 1; } }');
        $good = new Process($command, $project->root);
        expect($good->run())->toBe(0, $good->getErrorOutput());
        file_put_contents($project->root.'/src/Entry.php', '<?php namespace Example\Library; final class Entry { public function value(): int { return "bad"; } }');
        $bad = new Process($command, $project->root);
        expect($bad->run())->toBe(1);
        $report = json_decode($bad->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect(array_column($report['findings'], 'file'))->toBe(['src/Entry.php'])
            ->and(array_column($report['findings'], 'rule'))->toBe(['return.type']);
    });
});

it('rejects symlinked or missing configured type evidence', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry {}',
        'phpstan.neon.dist' => "parameters:\n    stubFiles:\n        - evidence.php\n",
        'actual.php' => '<?php',
    ], function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->managedFiles())->toThrow(RuntimeException::class, 'Invalid local PHPStan stubFiles evidence');
        symlink($project->root.'/actual.php', $project->root.'/evidence.php');
        expect(fn () => $installer->managedFiles())->toThrow(RuntimeException::class, 'Invalid local PHPStan stubFiles evidence');
    });
});

it('deduplicates identical diagnostics without collapsing distinct Composer contexts', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $diagnostics = new Diagnostics($project, new CatalogSet($project));
        $path = $project->root.'/app/Features/Billing/Actions/Issue.php';
        $message = ['message' => 'Unresolved resource.', 'line' => 3, 'identifier' => 'architecture.writeOwner.unknown'];
        $json = json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 2],
            'files' => [$path => ['errors' => 2, 'messages' => [$message, $message]]],
            'errors' => [],
        ], JSON_THROW_ON_ERROR);
        $root = $diagnostics->phpstan($json, 1, '.')['findings'];
        $host = $diagnostics->phpstan($json, 1, 'apps/host')['findings'];
        $report = $diagnostics->report([...$root, ...$host], [], ['phpstan']);
        expect($report['total_findings'])->toBe(2)
            ->and($report['unknowns'])->toBe(2)
            ->and($report['violations'])->toBe(0)
            ->and(array_unique(array_column($report['findings'], 'context')))->toHaveCount(2);
    });
});

it('keeps local PHPStan type evidence isolated by observed Composer member', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/workspace","extra":{"dune":{"workspace":{"members":["apps/first","apps/second"]}}}}',
        'phpstan.neon' => "parameters:\n    scanFiles:\n        - evidence/Root.php\n",
        'evidence/Root.php' => '<?php',
        'apps/first/composer.json' => '{"name":"example/first","autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'apps/first/app/Entry.php' => '<?php namespace App; final class Entry {}',
        'apps/first/phpstan.neon' => "includes:\n    - types.neon\n",
        'apps/first/types.neon' => "parameters:\n    stubFiles:\n        - '%currentWorkingDirectory%/Sdk.stub.php'\n",
        'apps/first/Sdk.stub.php' => '<?php',
        'apps/second/composer.json' => '{"name":"example/second","autoload":{"psr-4":{"App\\\\":"app/"}}}',
        'apps/second/app/Entry.php' => '<?php namespace App; final class Entry {}',
        'apps/second/phpstan.neon' => "parameters:\n    stubFiles:\n        - Sdk.stub.php\n",
        'apps/second/Sdk.stub.php' => '<?php',
    ], function (Project $project): void {
        $evidence = new AnalysisEvidence($project);
        expect($evidence->collect('.', ['.'])['scanFiles'])->toBe(['evidence/Root.php'])
            ->and($evidence->collect('apps/first', ['apps/first'])['stubFiles'])->toBe(['apps/first/Sdk.stub.php'])
            ->and($evidence->collect('apps/second', ['apps/second'])['stubFiles'])->toBe(['apps/second/Sdk.stub.php']);
        file_put_contents($project->root.'/apps/first/types.neon', "parameters:\n    stubFiles:\n        - ../second/Sdk.stub.php\n");
        expect(fn () => $evidence->collect('apps/first', ['apps/first']))->toThrow(RuntimeException::class, 'Invalid local PHPStan stubFiles evidence');
    });
});

it('rejects malformed native evidence shapes and outside workspace includes', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry {}',
    ], function (Project $project): void {
        $evidence = new AnalysisEvidence($project);
        $config = $project->root.'/phpstan.neon';
        foreach (['scalar', 'includes: false', 'includes: [1]', 'parameters: false', 'parameters: {stubFiles: null}', 'parameters: {paths: [1]}', 'includes: [../outside.neon]', 'includes: ["%unknown%/types.neon"]'] as $invalid) {
            file_put_contents($config, $invalid);
            expect(fn () => $evidence->collect('.', ['.']))->toThrow(RuntimeException::class);
        }
        file_put_contents($config, "# An empty configuration\n");
        expect($evidence->collect('.', ['.']))->toBe(['stubFiles' => [], 'scanFiles' => [], 'paths' => [], 'excludePaths' => []]);
    });
});

it('never reimports managed evidence or traverses dependency paths as supplemental analysis', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}},"config":{"vendor-dir":"deps"}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry {}',
        'phpstan.neon' => "includes:\n    - .dune/phpstan.neon\n    - deps/package/extension.neon\nparameters:\n    stubFiles:\n        - '%rootDir%/../../../evidence.stub.php'\n    scanFiles:\n        - deps/real.php\n    paths:\n        - deps/package/Entry.php\n        - .dune/Generated.php\n",
        'evidence.stub.php' => '<?php',
        'deps/real.php' => '<?php',
        'deps/phpstan/phpstan/.keep' => '',
        'local/Entry.php' => '<?php',
        'local/extension.neon' => 'parameters: {stubFiles: [missing.php]}',
        '.dune/phpstan.neon' => 'parameters: {stubFiles: [missing.php]}',
    ], function (Project $project): void {
        symlink($project->root.'/local', $project->root.'/deps/package');
        $evidence = new AnalysisEvidence($project);
        expect($evidence->collect('.', ['.']))->toBe(['stubFiles' => ['evidence.stub.php'], 'scanFiles' => ['deps/real.php'], 'paths' => [], 'excludePaths' => []]);
        file_put_contents($project->root.'/phpstan.neon', "includes:\n    - .dune/phpstan.neon\n");
        unlink($project->root.'/evidence.stub.php');
        expect($evidence->collect('.', ['.']))->toBe(['stubFiles' => [], 'scanFiles' => [], 'paths' => [], 'excludePaths' => []]);
        file_put_contents($project->root.'/phpstan.neon', "parameters:\n    scanFiles:\n        - deps/package/Entry.php\n");
        expect(fn () => $evidence->collect('.', ['.']))->toThrow(RuntimeException::class, 'Invalid local PHPStan scanFiles evidence');
    });
});

it('deduplicates console and structured diagnostics without masking raw report completeness', function (): void {
    duneFixture(duneApp([
        'vendor/autoload.php' => '<?php',
        'vendor/phpstan/phpstan/phpstan.phar' => <<<'PHP'
<?php
$file = getcwd().'/app/Features/Billing/Actions/Issue.php';
$message = ['message' => 'Unresolved repeated operation.', 'identifier' => 'architecture.writeOwner.unknown', 'line' => 1];
echo json_encode(['totals' => ['errors' => 0, 'file_errors' => 2], 'files' => [$file => ['errors' => 2, 'messages' => [$message, $message]]], 'errors' => []]);
exit(1);
PHP,
    ]), function (Project $project): void {
        new Installer($project)->install();
        foreach (['analyse', 'check'] as $command) {
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', $command], $project->root);
            expect($process->run())->toBe(0, $process->getErrorOutput())
                ->and(substr_count($process->getOutput(), 'Unresolved repeated operation.'))->toBe(1);
        }
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(0);
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['total_findings'])->toBe(1)->and($report['unknowns'])->toBe(1);
    });
});

it('preserves declared Testing analyseAndScan exclusions for test-only traits', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry {}',
        'src/Testing/EntryTrait.php' => '<?php namespace Example\Library\Testing; trait EntryTrait { public function id(): int { return 1; } }',
        'tests/UsesTrait.php' => '<?php namespace Example\Tests; use Example\Library\Testing\EntryTrait; final class UsesTrait { use EntryTrait; }',
        'phpstan.neon' => "parameters:\n    level: 8\n    paths:\n        - src\n    excludePaths:\n        analyseAndScan:\n            - '*/Testing/*'\n",
        'vendor/autoload.php' => '<?php',
    ], function (Project $project): void {
        mkdir($project->root.'/vendor/phpstan/phpstan', 0775, true);
        symlink(dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', $project->root.'/vendor/phpstan/phpstan/phpstan.phar');
        expect(new AnalysisEvidence($project)->collect('.', ['.'])['excludePaths'])->toContain('*/Testing/*');
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(0, $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['blockers'])->toBe([])
            ->and(array_column($report['findings'], 'rule'))->not->toContain('trait.unused');
    });
});

it('still reports unused traits outside declared Testing exclusions', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry {}',
        'src/Testing/EntryTrait.php' => '<?php namespace Example\Library\Testing; trait EntryTrait { public function id(): int { return 1; } }',
        'tests/UsesTrait.php' => '<?php namespace Example\Tests; use Example\Library\Testing\EntryTrait; final class UsesTrait { use EntryTrait; }',
        'vendor/autoload.php' => '<?php',
    ], function (Project $project): void {
        mkdir($project->root.'/vendor/phpstan/phpstan', 0775, true);
        symlink(dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', $project->root.'/vendor/phpstan/phpstan/phpstan.phar');
        new Installer($project)->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['blockers'])->toBe([])
            ->and(array_column($report['findings'], 'rule'))->toContain('trait.unused');
    });
});

it('does not let analyseAndScan exclusions hide analysed source', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\Library; final class Entry { public function value(): int { return "bad"; } }',
        'phpstan.neon' => "parameters:\n    level: 8\n    paths:\n        - src\n    excludePaths:\n        analyseAndScan:\n            - src\n",
        'vendor/autoload.php' => '<?php',
    ], function (Project $project): void {
        mkdir($project->root.'/vendor/phpstan/phpstan', 0775, true);
        symlink(dirname(__DIR__).'/vendor/phpstan/phpstan/phpstan.phar', $project->root.'/vendor/phpstan/phpstan/phpstan.phar');
        expect(new AnalysisEvidence($project)->collect('.', ['.'])['excludePaths'])->toBe([]);
        $installer = new Installer($project);
        expect($installer->managedFiles()['.dune/phpstan.neon'])->not->toContain('excludePaths');
        $installer->install();
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/dune', 'diagnose', '--json'], $project->root);
        expect($process->run())->toBe(1, $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($report['blockers'])->toBe([])
            ->and(array_column($report['findings'], 'rule'))->toContain('return.type');
    });
});

it('rejects malformed PHPStan excludePaths shapes instead of silently ignoring them', function (): void {
    duneFixture([
        'composer.json' => '{"name":"example/library","autoload":{"psr-4":{"Example\\\\Library\\\\":"src/"}}}',
        'src/Entry.php' => '<?php namespace Example\\Library; final class Entry {}',
    ], function (Project $project): void {
        $evidence = new AnalysisEvidence($project);
        $config = $project->root.'/phpstan.neon';

        foreach ([
            "parameters:\n    excludePaths: false\n",
            "parameters:\n    excludePaths:\n        analyse: src/Testing\n",
            "parameters:\n    excludePaths:\n        analyseAndScan: src/Testing\n",
            "parameters:\n    excludePaths:\n        analyseAndScan:\n            - 1\n",
            "parameters:\n    excludePaths:\n        unknown:\n            - '*/Testing/*'\n",
            "parameters:\n    excludePaths:\n        - '*/Testing/*'\n",
        ] as $invalid) {
            file_put_contents($config, $invalid);
            expect(fn () => $evidence->collect('.', ['.']))->toThrow(RuntimeException::class);
        }
    });
});
