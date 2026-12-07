<?php

declare(strict_types=1);

use AIArmada\Dune\Installer;
use AIArmada\Dune\Project;

it('installs agent context without Boost and preserves consumer instructions', function (): void {
    duneFixture(duneApp([
        'AGENTS.md' => "# Project policy\n\nKeep consumer instructions.\n",
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect($installer->changes())->toHaveKeys(['AGENTS.md', '.agents/skills/dune-development/SKILL.md'])
            ->and(is_file($project->root.'/.agents/skills/dune-development/SKILL.md'))->toBeFalse();
        $installer->install();
        $guidelines = file_get_contents($project->root.'/AGENTS.md');
        expect($guidelines)->toStartWith("# Project policy\n\nKeep consumer instructions.\n")
            ->toContain('vendor/bin/dune rules', '<!-- dune:guidelines:start -->')
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/SKILL.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/SKILL.md'))
            ->and($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([]);
        file_put_contents($project->root.'/AGENTS.md', str_replace('vendor/bin/dune rules', 'skip rules', (string) $guidelines));
        unlink($project->root.'/.agents/skills/dune-development/SKILL.md');
        expect(implode("\n", $installer->drift()))->toContain('AGENTS.md', '.agents/skills/dune-development/SKILL.md');
        $installer->install();
        expect(file_get_contents($project->root.'/AGENTS.md'))->toBe($guidelines)
            ->and($installer->drift())->toBe([]);
    });
});

it('reconciles native and Boost guidelines while preserving other content and skills', function (): void {
    duneFixture(duneApp([
        'boost.json' => '{"agents":["codex","claude_code","cursor","copilot"],"guidelines":true,"skills":["dune-development"],"packages":["aiarmada/dune"]}',
        'AGENTS.md' => "Consumer policy\n",
        '.agents/skills/custom/SKILL.md' => 'Custom skill',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $file = $project->root.'/AGENTS.md';
        $native = (string) file_get_contents($file);
        $canonical = (string) file_get_contents(dirname(__DIR__).'/resources/boost/guidelines/core.blade.php');
        $boost = "<laravel-boost-guidelines>\nLaravel rules\n\n".$canonical."\nOther package rules\n</laravel-boost-guidelines>\n";
        file_put_contents($file, $native."\n".$boost);
        expect(implode("\n", $installer->drift()))->toContain('AGENTS.md');
        $installer->install();
        $content = (string) file_get_contents($file);
        expect(substr_count($content, '<!-- dune:guidelines:start -->'))->toBe(1)
            ->and($content)->toContain($boost, 'Consumer policy')
            ->and(file_get_contents($project->root.'/CLAUDE.md'))->toContain('vendor/bin/dune rules')
            ->and(file_get_contents($project->root.'/.agents/skills/custom/SKILL.md'))->toBe('Custom skill')
            ->and($installer->changes())->toBe([])
            ->and($installer->drift())->toBe([]);
        foreach (['.agents', '.claude', '.cursor', '.github'] as $directory) {
            expect(file_get_contents($project->root.'/'.$directory.'/skills/dune-development/SKILL.md'))->toBe(file_get_contents(dirname(__DIR__).'/resources/boost/skills/dune-development/SKILL.md'));
        }
        file_put_contents($file, str_replace($canonical, '', $content));
        unlink($project->root.'/boost.json');
        $installer->install();
        expect(substr_count((string) file_get_contents($file), '<!-- dune:guidelines:start -->'))->toBe(1)
            ->and($installer->drift())->toBe([]);
    });
});

it('rejects malformed ownership boundaries and symlinked resources before writing', function (): void {
    duneFixture(duneApp([
        'AGENTS.md' => '<!-- dune:guidelines:start -->',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Malformed Dune guideline markers')
            ->and(is_dir($project->root.'/.dune'))->toBeFalse();
        unlink($project->root.'/AGENTS.md');
        symlink($project->root.'/composer.json', $project->root.'/AGENTS.md');
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unsafe Dune agent resource');
    });
});

it('removes deselected agent resources without leaving obsolete guidelines or deleting consumer instructions', function (): void {
    duneFixture(duneApp([
        'composer.json' => '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"dune":{"agents":["claude_code","cursor"]}}}',
        'CLAUDE.md' => "Consumer Claude policy\n",
        '.cursor/skills/custom/SKILL.md' => 'Custom Cursor skill',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        $installer->install();
        $manifest = $project->manifest();
        $manifest['extra']['dune']['agents'] = [];
        file_put_contents($project->root.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        expect($installer->changes())->toMatchArray([
            'CLAUDE.md' => 'update',
            '.claude/skills/dune-development/SKILL.md' => 'delete',
            '.cursor/skills/dune-development/SKILL.md' => 'delete',
        ])->and(implode("\n", $installer->drift()))->toContain('CLAUDE.md', '.claude/skills/dune-development/SKILL.md');
        $installer->install();
        expect(is_dir($project->root.'/.claude/skills/dune-development'))->toBeFalse()
            ->and(is_dir($project->root.'/.cursor/skills/dune-development'))->toBeFalse()
            ->and(file_get_contents($project->root.'/CLAUDE.md'))->toContain('Consumer Claude policy')->not->toContain('dune:guidelines')
            ->and(file_get_contents($project->root.'/.cursor/skills/custom/SKILL.md'))->toBe('Custom Cursor skill')
            ->and($installer->drift())->toBe([]);
    });
});

it('refuses unowned files in a reserved Dune skill directory', function (): void {
    duneFixture(duneApp([
        '.agents/skills/dune-development/notes.md' => 'Consumer data',
    ]), function (Project $project): void {
        $installer = new Installer($project);
        expect(fn () => $installer->install())->toThrow(RuntimeException::class, 'Unexpected files in reserved Dune skill directory')
            ->and(file_get_contents($project->root.'/.agents/skills/dune-development/notes.md'))->toBe('Consumer data')
            ->and(is_file($project->root.'/AGENTS.md'))->toBeFalse();
    });
});
